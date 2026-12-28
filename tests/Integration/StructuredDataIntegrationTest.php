<?php

/**
 * Full JSON-LD structured data output, variant validity and parent-mode fallback.
 *
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 */

declare(strict_types=1);

namespace Empiricompany\ConfigurableChildPrice\Tests\Integration;

use Mage;
use Mage_Catalog_Model_Resource_Product_Action as ProductAction;
use MM_ConfigurableChildPrice_Helper_Data as Helper;

final class StructuredDataIntegrationTest extends ConfigurableChildPriceTestCase
{
    public function testFullJsonLdUsesChildPricesAndChildSpecialValidity(): void
    {
        $fixture = $this->createFixture([
            'child_b_data' => [
                'special_price' => 7.0,
                'special_from_date' => '2020-01-01 00:00:00',
                'special_to_date' => '2027-12-31 23:59:59',
            ],
        ]);
        $parent = $this->loadProduct((int) $fixture['parent_id']);
        $data = $this->renderJsonLd($parent);

        self::assertSame('ProductGroup', $data['@type'] ?? null);
        self::assertIsArray($data['hasVariant'] ?? null);
        self::assertCount(2, $data['hasVariant']);

        $childA = $this->loadProduct((int) $fixture['child_a_id']);
        $childB = $this->loadProduct((int) $fixture['child_b_id']);
        $variants = $this->variantsBySku($data);
        $helper = Mage::helper('structureddata');

        $variantA = $variants[(string) $childA->getSku()] ?? null;
        $variantB = $variants[(string) $childB->getSku()] ?? null;
        self::assertIsArray($variantA);
        self::assertIsArray($variantB);

        $expectedA = $helper->formatPrice($helper->getDisplayPrice($parent, 10.0));
        $expectedB = $helper->formatPrice($helper->getDisplayPrice($parent, 7.0));
        self::assertSame($expectedA, $variantA['offers']['price']);
        self::assertSame($expectedB, $variantB['offers']['price']);

        self::assertSame(
            $helper->getFallbackPriceValidUntil($parent->getStoreId()),
            $variantA['offers']['priceValidUntil'],
        );
        self::assertSame('2027-12-31', $variantB['offers']['priceValidUntil']);
    }

    public function testFullJsonLdFallsBackToParentPricingInParentModeAndGlobalOff(): void
    {
        $fixture = $this->createFixture([
            'parent_mode' => Helper::MODE_PARENT,
            'parent_price' => 30.0,
            'out_of_stock_child' => true,
        ]);
        $parentId = (int) $fixture['parent_id'];
        $this->setGlobalEnabled(true);

        $parent = $this->loadProduct($parentId);
        $data = $this->renderJsonLd($parent);
        self::assertSame('ProductGroup', $data['@type'] ?? null);
        self::assertCount(3, $data['hasVariant'] ?? []);

        $helper = Mage::helper('structureddata');
        $expectedPrice = $helper->formatPrice($helper->getDisplayPrice($parent, 30.0));
        $variants = $this->variantsBySku($data);
        foreach ($variants as $sku => $variant) {
            self::assertSame($expectedPrice, $variant['offers']['price'], $sku);
        }
        $childA = $this->loadProduct((int) $fixture['child_a_id']);
        $childC = $this->loadProduct((int) $fixture['child_c_id']);
        self::assertStringContainsString('InStock', $variants[(string) $childA->getSku()]['offers']['availability']);
        self::assertStringContainsString('OutOfStock', $variants[(string) $childC->getSku()]['offers']['availability']);

        $resource = Mage::getResourceSingleton('catalog/product_action');
        self::assertInstanceOf(ProductAction::class, $resource);
        $resource->updateAttributes([$parentId], [
            'configurable_child_price_mode' => Helper::MODE_DEFAULT,
            'price' => 30.0,
            'special_price' => null,
        ], 0);
        $this->setGlobalEnabled(false);

        $parent = $this->loadProduct($parentId);
        $data = $this->renderJsonLd($parent);
        self::assertSame('ProductGroup', $data['@type'] ?? null);
        $variants = $this->variantsBySku($data);
        foreach ($variants as $sku => $variant) {
            self::assertSame($expectedPrice, $variant['offers']['price'], $sku);
        }
    }

    public function testJsonLdHidesVariantOffersWhenMsrpHidesPrice(): void
    {
        $fixture = $this->createFixture();
        $this->setConfigValue('sales/msrp/enabled', '1');
        $this->setConfigValue('sales/msrp/apply_for_all', '1');

        $parent = $this->loadProduct((int) $fixture['parent_id']);
        $data = $this->renderJsonLd($parent);

        self::assertSame('ProductGroup', $data['@type'] ?? null);
        $variants = $this->variantsBySku($data);
        self::assertCount(2, $variants);
        foreach ($variants as $sku => $variant) {
            self::assertArrayNotHasKey('offers', $variant, $sku);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function renderJsonLd(\Mage_Catalog_Model_Product $product): array
    {
        Mage::register('current_product', $product, true);
        try {
            $block = Mage::app()->getLayout()->createBlock('structureddata/jsonld_product');
            $html = (string) $block->toHtml();
        } finally {
            Mage::unregister('current_product');
        }
        self::assertNotSame('', $html);
        self::assertSame(
            1,
            preg_match('#<script[^>]*type="application/ld\+json"[^>]*>(.*?)</script>#s', $html, $matches),
            'No JSON-LD script was rendered.',
        );
        $decoded = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, array<string, mixed>>
     */
    private function variantsBySku(array $data): array
    {
        $variants = [];
        foreach ($data['hasVariant'] ?? [] as $variant) {
            if (!is_array($variant) || !isset($variant['sku'])) {
                continue;
            }
            $variants[(string) $variant['sku']] = $variant;
        }
        return $variants;
    }
}
