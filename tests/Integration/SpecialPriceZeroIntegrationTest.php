<?php

/**
 * Special price 0 on a child product in child price mode across price chain, cart, index, mirror,
 * storefront, JSON-LD, feed and content negotiation.
 *
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 */

declare(strict_types=1);

namespace Empiricompany\ConfigurableChildPrice\Tests\Integration;

use Mage;
use Mage_Catalog_Model_Resource_Product_Action as ProductAction;
use Mage_Customer_Model_Group as CustomerGroup;
use Maho\DataObject;
use Maho\Event;
use Maho\Event\Observer;
use MM_ConfigurableChildPrice_Model_ContentNegotiation_Observer as ContentObserver;
use MM_ConfigurableChildPrice_Model_FeedManager_Mapper as FeedMapper;
use MM_ConfigurableChildPrice_Service_Parent_Price_Mirror as Mirror;

final class SpecialPriceZeroIntegrationTest extends ConfigurableChildPriceTestCase
{
    private function applyZeroSpecialPrice(int $childId): void
    {
        $resource = Mage::getResourceSingleton('catalog/product_action');
        self::assertInstanceOf(ProductAction::class, $resource);
        $resource->updateAttributes([$childId], [
            'special_price' => 0.0,
            'special_from_date' => null,
            'special_to_date' => null,
        ], 1);
    }

    public function testPriceChainAndCartWithZeroSpecialPrice(): void
    {
        $fixture = $this->createFixture();
        $parentId = (int) $fixture['parent_id'];
        $childAId = (int) $fixture['child_a_id'];
        $this->applyZeroSpecialPrice($childAId);

        $childA = $this->loadProduct($childAId);
        self::assertEqualsWithDelta(0.0, (float) $childA->getFinalPrice(), 0.0001);

        $parent = $this->loadProduct($parentId);
        $priceModel = $this->childPriceModel($parent);
        $childPrices = $priceModel->getChildPrices($parent);
        self::assertEqualsWithDelta(0.0, $childPrices[$childAId]['final'], 0.0001);
        self::assertEqualsWithDelta(0.0, $childPrices[$childAId]['raw_final'], 0.0001);
        self::assertEqualsWithDelta(10.0, $childPrices[$childAId]['regular'], 0.0001);
        self::assertEqualsWithDelta(0.0, $priceModel->getFinalPrice(1.0, $parent), 0.0001);

        $from = $priceModel->getFromPrice($parent);
        self::assertIsArray($from);
        self::assertEqualsWithDelta(0.0, $from['final'], 0.0001);
        self::assertEqualsWithDelta(10.0, $from['regular'], 0.0001);

        $variantPrices = $priceModel->getVariantPriceMap($parent);
        self::assertEqualsWithDelta(0.0, $variantPrices[$childAId]['final'], 0.0001);

        $cart = $this->addSelectedChildToQuote($parentId, (int) $fixture['attribute_id'], (int) $fixture['value_a']);
        self::assertEqualsWithDelta(0.0, (float) $cart['item']->getPrice(), 0.0001);
        self::assertEqualsWithDelta(0.0, (float) $cart['item']->getRowTotal(), 0.0001);

        $cartB = $this->addSelectedChildToQuote($parentId, (int) $fixture['attribute_id'], (int) $fixture['value_b']);
        self::assertEqualsWithDelta(20.0, (float) $cartB['item']->getPrice(), 0.0001);
    }

    public function testIndexerAndMirrorWithZeroSpecialPrice(): void
    {
        $fixture = $this->createFixture();
        $parentId = (int) $fixture['parent_id'];
        $childAId = (int) $fixture['child_a_id'];
        $this->applyZeroSpecialPrice($childAId);

        Mage::getResourceSingleton('catalog/product_indexer_price')->reindexProductIds($this->productIds);

        $row = $this->priceIndexRow($parentId, 1, CustomerGroup::NOT_LOGGED_IN_ID);
        self::assertEqualsWithDelta(10.0, (float) $row['price'], 0.0001);
        self::assertEqualsWithDelta(0.0, (float) $row['final_price'], 0.0001);
        self::assertEqualsWithDelta(0.0, (float) $row['min_price'], 0.0001);
        self::assertEqualsWithDelta(20.0, (float) $row['max_price'], 0.0001);

        $childRow = $this->priceIndexRow($childAId, 1, CustomerGroup::NOT_LOGGED_IN_ID);
        self::assertEqualsWithDelta(10.0, (float) $childRow['price'], 0.0001);
        self::assertEqualsWithDelta(0.0, (float) $childRow['final_price'], 0.0001);

        (new Mirror())->syncParents([$parentId]);
        $parent = $this->loadProduct($parentId);
        self::assertEqualsWithDelta(10.0, (float) $parent->getPrice(), 0.0001);
        self::assertEqualsWithDelta(0.0, (float) $parent->getData('special_price'), 0.0001);
        self::assertEqualsWithDelta(0.0, (float) $parent->getFinalPrice(), 0.0001);

        $storeProduct = $this->loadProduct($parentId, 0);
        self::assertEqualsWithDelta(10.0, (float) $storeProduct->getPrice(), 0.0001);
        self::assertEqualsWithDelta(0.0, (float) $storeProduct->getData('special_price'), 0.0001);
    }

    public function testStorefrontAndStructuredDataWithZeroSpecialPrice(): void
    {
        $fixture = $this->createFixture();
        $parentId = (int) $fixture['parent_id'];
        $childAId = (int) $fixture['child_a_id'];
        $this->applyZeroSpecialPrice($childAId);

        $parent = $this->loadProduct($parentId);
        $block = Mage::app()->getLayout()->createBlock('catalog/product_view_type_configurable');
        $block->setProduct($parent);
        $config = Mage::helper('core')->jsonDecode($block->getJsonConfig());
        self::assertIsArray($config);
        $entry = $config['childPrices'][(string) $childAId];
        self::assertEqualsWithDelta(0.0, (float) $entry['price'], 0.0001);
        self::assertEqualsWithDelta(10.0, (float) $entry['oldPrice'], 0.0001);
        self::assertMatchesRegularExpression('/(?<!\d)0[.,]00/u', (string) ($entry['priceHtml'] ?? ''));
        self::assertEqualsWithDelta(0.0, (float) $config['fromPrice']['price'], 0.0001);
        self::assertEqualsWithDelta(0.0, (float) $config['basePrice'], 0.0001);
        self::assertEqualsWithDelta(10.0, (float) $config['oldPrice'], 0.0001);

        $listingBlock = Mage::app()->getLayout()->createBlock('configurablechildprice/catalog_product_price');
        $listingBlock->setTemplate('catalog/product/price.phtml');
        $listingBlock->setData('display_minimal_price', true);
        $listingBlock->setProduct($parent);
        $html = $listingBlock->toHtml();
        self::assertStringContainsString('configurablechildprice-from', $html);
        self::assertMatchesRegularExpression('/(?<!\d)0[.,]00/u', $html);
        self::assertDoesNotMatchRegularExpression('/(?<!\d)999[.,]00/u', $html);

        $selectedParent = $this->loadProduct($parentId);
        $selectedParent->addCustomOption('simple_product', (string) $childAId);
        $selectedBlock = Mage::app()->getLayout()->createBlock('configurablechildprice/catalog_product_price');
        $selectedBlock->setTemplate('catalog/product/price.phtml');
        $selectedBlock->setProduct($selectedParent);
        self::assertMatchesRegularExpression('/(?<!\d)0[.,]00/u', $selectedBlock->toHtml());

        Mage::register('current_product', $parent, true);
        try {
            $structuredBlock = Mage::app()->getLayout()->createBlock('structureddata/jsonld_product');
            $structuredBlock->setProduct($parent);
            $groupData = (new \ReflectionMethod($structuredBlock, '_getProductGroupData'))->invoke($structuredBlock, $parent);
        } finally {
            Mage::unregister('current_product');
        }
        self::assertIsArray($groupData);
        self::assertCount(1, $groupData['hasVariant'] ?? [], 'The zero-priced variant is omitted from JSON-LD.');
    }

    public function testFeedAndContentNegotiationWithZeroSpecialPrice(): void
    {
        $fixture = $this->createFixture();
        $parentId = (int) $fixture['parent_id'];
        $childAId = (int) $fixture['child_a_id'];
        $this->applyZeroSpecialPrice($childAId);
        (new Mirror())->syncParents([$parentId]);

        $parent = $this->loadProduct($parentId);
        $parent->setCustomerGroupId(CustomerGroup::NOT_LOGGED_IN_ID);
        $priced = clone $parent;
        $priced->addCustomOption('attributes', Mage::helper('core')->jsonEncode([
            (int) $fixture['attribute_id'] => (string) $fixture['value_a'],
        ]));
        $priced->setFinalPrice(null);
        self::assertEqualsWithDelta(0.0, (float) $priced->getFinalPrice(1), 0.0001);

        $feed = Mage::getModel('feedmanager/feed')->setPlatform('google')->setStoreId(1)->setTaxMode('excl');
        $mapper = new FeedMapper($feed);
        $mapper->setExtractGallery(false);
        $childA = $this->loadProduct($childAId);
        $row = $mapper->extractProductData($childA);
        self::assertEqualsWithDelta(0.0, (float) $row['final_price'], 0.0001);
        self::assertEqualsWithDelta(10.0, (float) $row['regular_price'], 0.0001);
        self::assertEqualsWithDelta(0.0, (float) $row['special_price'], 0.0001);
        self::assertEqualsWithDelta(0.0, (float) $row['parent_final_price'], 0.0001);
        self::assertEqualsWithDelta(0.0, (float) $row['parent_special_price'], 0.0001);

        $pricedModel = (new \ReflectionMethod($mapper, '_withVariantPrices'))->invoke($mapper, $childA, $childA);
        self::assertEqualsWithDelta(0.0, (float) $pricedModel->getData('final_price'), 0.0001);
        self::assertEqualsWithDelta(10.0, (float) $pricedModel->getData('price'), 0.0001);

        $transport = new DataObject(['variants' => [['child' => $childA, 'price' => 10.0]]]);
        $observer = new Observer([
            'event' => new Event([
                'product' => $parent,
                'variants' => $transport,
            ]),
        ]);
        (new ContentObserver())->applyChildVariantPrices($observer);
        self::assertEqualsWithDelta(0.0, (float) $transport->getData('variants')[0]['price'], 0.0001);
    }
}
