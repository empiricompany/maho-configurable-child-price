<?php

/**
 * Storefront price block, listing From label, price/tier HTML config and server qty increments.
 *
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 */

declare(strict_types=1);

namespace Empiricompany\ConfigurableChildPrice\Tests\Integration;

use Mage;
use Mage_Customer_Model_Group as CustomerGroup;

final class StorefrontBlockIntegrationTest extends ConfigurableChildPriceTestCase
{
    public function testListingPriceBlockRendersFromLabelAndClearsInheritedPrices(): void
    {
        $fixture = $this->createFixture();
        $parent = $this->loadProduct((int) $fixture['parent_id']);
        $parent->setData('minimal_price', 5.0);
        $parent->setData('tier_price', [['price' => 1.0, 'price_qty' => 1]]);
        $parent->setData('group_price', [['price' => 2.0, 'cust_group' => 0, 'website_id' => 0]]);

        $block = Mage::app()->getLayout()->createBlock('configurablechildprice/catalog_product_price');
        $block->setTemplate('catalog/product/price.phtml');
        $block->setData('display_minimal_price', true);
        $block->setProduct($parent);
        $html = $block->toHtml();

        self::assertStringContainsString('configurablechildprice-price', $html);
        self::assertStringContainsString('configurablechildprice-from', $html);
        self::assertMatchesRegularExpression('/(?<!\d)10[.,]00/u', $html);
        self::assertDoesNotMatchRegularExpression('/(?<!\d)(999|5|1|2)[.,]00/u', $html);
    }

    public function testJsonConfigContainsChildPriceHtmlTierHtmlAndFromPriceHtml(): void
    {
        $fixture = $this->createFixture([
            'child_a_data' => ['tier_price' => [[
                'website_id' => 0,
                'cust_group' => CustomerGroup::CUST_GROUP_ALL,
                'price_qty' => 2,
                'price' => 9.0,
            ]]],
            'child_b_data' => ['tier_price' => [[
                'website_id' => 0,
                'cust_group' => CustomerGroup::CUST_GROUP_ALL,
                'price_qty' => 2,
                'price' => 18.0,
            ]]],
        ]);
        $parent = $this->loadProduct((int) $fixture['parent_id']);
        $block = Mage::app()->getLayout()->createBlock('catalog/product_view_type_configurable');
        $block->setProduct($parent);
        $config = Mage::helper('core')->jsonDecode($block->getJsonConfig());
        self::assertIsArray($config);

        $childA = $config['childPrices'][(string) $fixture['child_a_id']];
        self::assertArrayHasKey('priceHtml', $childA);
        self::assertMatchesRegularExpression('/(?<!\d)10[.,]00/u', $childA['priceHtml']);
        self::assertStringNotContainsString('999.00', $childA['priceHtml']);
        self::assertArrayHasKey('tierHtml', $childA);
        self::assertStringContainsString('tier-prices', $childA['tierHtml']);
        self::assertMatchesRegularExpression('/(?<!\d)9[.,]00/u', $childA['tierHtml']);

        $childB = $config['childPrices'][(string) $fixture['child_b_id']];
        self::assertArrayHasKey('tierHtml', $childB);
        self::assertMatchesRegularExpression('/(?<!\d)18[.,]00/u', $childB['tierHtml']);

        self::assertArrayHasKey('priceHtml', $config['fromPrice']);
        self::assertMatchesRegularExpression('/(?<!\d)10[.,]00/u', $config['fromPrice']['priceHtml']);
        self::assertArrayHasKey('labels', $config);
        foreach (['regularPrice', 'specialPrice', 'exclTax', 'inclTax', 'qtyIncrements', 'inStock', 'outOfStock'] as $label) {
            self::assertArrayHasKey($label, $config['labels']);
            self::assertNotSame('', $config['labels'][$label]);
        }
    }

    public function testServerQtyIncrementsBlockUsesSelectedChildIncrements(): void
    {
        $fixture = $this->createFixture([
            'child_a_qty_increments' => 2,
            'parent_qty_increments' => 3,
        ]);
        $parent = $this->loadProduct((int) $fixture['parent_id']);
        $parent->setCustomerGroupId(CustomerGroup::NOT_LOGGED_IN_ID);
        $parent->addCustomOption('simple_product', (string) $fixture['child_a_id']);
        Mage::register('current_product', $parent, true);
        try {
            $block = Mage::app()->getLayout()->createBlock('cataloginventory/qtyincrements');
            $block->setTemplate('cataloginventory/qtyincrements.phtml');
            $html = (string) $block->toHtml();
        } finally {
            Mage::unregister('current_product');
        }

        self::assertStringContainsString('configurablechildprice-qty-increments', $html);
        self::assertStringContainsString('increments of 2', $html);
        self::assertStringNotContainsString('increments of 3', $html);
    }
}
