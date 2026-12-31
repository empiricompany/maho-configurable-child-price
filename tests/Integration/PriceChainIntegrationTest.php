<?php

/**
 * Full child price chain: special price dates, group price, tier price and store scope.
 *
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 */

declare(strict_types=1);

namespace Empiricompany\ConfigurableChildPrice\Tests\Integration;

use Mage;
use Mage_Catalog_Model_Resource_Product_Action as ProductAction;
use Mage_Customer_Model_Group as CustomerGroup;

final class PriceChainIntegrationTest extends ConfigurableChildPriceTestCase
{
    public function testSpecialPriceDateWindowOnSelectedChildAppliesInCartAndIndex(): void
    {
        $fixture = $this->createFixture();
        $parentId = (int) $fixture['parent_id'];
        $childAId = (int) $fixture['child_a_id'];
        $resource = Mage::getResourceSingleton('catalog/product_action');
        self::assertInstanceOf(ProductAction::class, $resource);

        $resource->updateAttributes([$childAId], [
            'special_price' => 8.0,
            'special_from_date' => '2020-01-01 00:00:00',
            'special_to_date' => '2099-12-31 23:59:59',
        ], 1);

        $parent = $this->loadProduct($parentId);
        $priceModel = $this->childPriceModel($parent);
        $childPrices = $priceModel->getChildPrices($parent);
        self::assertEqualsWithDelta(8.0, (float) $childPrices[$childAId]['final'], 0.0001);
        self::assertEqualsWithDelta(10.0, (float) $childPrices[$childAId]['regular'], 0.0001);

        $cart = $this->addSelectedChildToQuote(
            $parentId,
            (int) $fixture['attribute_id'],
            (int) $fixture['value_a'],
        );
        self::assertEqualsWithDelta(8.0, (float) $cart['item']->getPrice(), 0.0001);

        Mage::getResourceSingleton('catalog/product_indexer_price')->reindexProductIds($this->productIds);
        $row = $this->priceIndexRow($parentId, 1, CustomerGroup::NOT_LOGGED_IN_ID);
        self::assertEqualsWithDelta(10.0, (float) $row['price'], 0.0001);
        self::assertEqualsWithDelta(8.0, (float) $row['final_price'], 0.0001);
        self::assertEqualsWithDelta(8.0, (float) $row['min_price'], 0.0001);
        self::assertEqualsWithDelta(20.0, (float) $row['max_price'], 0.0001);

        $resource->updateAttributes([$childAId], [
            'special_from_date' => '2020-01-01 00:00:00',
            'special_to_date' => '2020-12-31 23:59:59',
        ], 1);

        $parent = $this->loadProduct($parentId);
        $childPrices = $this->childPriceModel($parent)->getChildPrices($parent);
        self::assertEqualsWithDelta(10.0, (float) $childPrices[$childAId]['final'], 0.0001);
        $cart = $this->addSelectedChildToQuote(
            $parentId,
            (int) $fixture['attribute_id'],
            (int) $fixture['value_a'],
        );
        self::assertEqualsWithDelta(10.0, (float) $cart['item']->getPrice(), 0.0001);

        Mage::getResourceSingleton('catalog/product_indexer_price')->reindexProductIds($this->productIds);
        $row = $this->priceIndexRow($parentId, 1, CustomerGroup::NOT_LOGGED_IN_ID);
        self::assertEqualsWithDelta(10.0, (float) $row['final_price'], 0.0001);
        self::assertEqualsWithDelta(10.0, (float) $row['min_price'], 0.0001);
    }

    public function testCustomerGroupPriceAndTierPriceApplyToSelectedChild(): void
    {
        $fixture = $this->createFixture([
            'child_a_data' => [
                'group_price' => [[
                    'website_id' => 0,
                    'cust_group' => 1,
                    'price' => 7.0,
                ]],
                'tier_price' => [[
                    'website_id' => 0,
                    'cust_group' => CustomerGroup::CUST_GROUP_ALL,
                    'price_qty' => 2,
                    'price' => 6.0,
                ]],
            ],
            'child_b_data' => [
                'group_price' => [[
                    'website_id' => 0,
                    'cust_group' => 1,
                    'price' => 15.0,
                ]],
                'tier_price' => [[
                    'website_id' => 0,
                    'cust_group' => CustomerGroup::CUST_GROUP_ALL,
                    'price_qty' => 2,
                    'price' => 14.0,
                ]],
            ],
        ]);
        $parentId = (int) $fixture['parent_id'];

        $parent = $this->loadProduct($parentId);
        $parent->setCustomerGroupId(1);
        $priceModel = $this->childPriceModel($parent);
        $childPrices = $priceModel->getChildPrices($parent);
        self::assertEqualsWithDelta(7.0, (float) $childPrices[$fixture['child_a_id']]['final'], 0.0001);
        self::assertEqualsWithDelta(15.0, (float) $childPrices[$fixture['child_b_id']]['final'], 0.0001);
        self::assertEqualsWithDelta(7.0, (float) $parent->getFinalPrice(), 0.0001);

        $qtyTwoPrices = $priceModel->getChildPrices($parent, 2.0);
        self::assertEqualsWithDelta(6.0, (float) $qtyTwoPrices[$fixture['child_a_id']]['final'], 0.0001);

        $cart = $this->addSelectedChildToQuote(
            $parentId,
            (int) $fixture['attribute_id'],
            (int) $fixture['value_a'],
        );
        self::assertEqualsWithDelta(10.0, (float) $cart['item']->getPrice(), 0.0001);

        $qtyTwoCart = $this->addSelectedChildToQuote(
            $parentId,
            (int) $fixture['attribute_id'],
            (int) $fixture['value_a'],
            2.0,
        );
        self::assertEqualsWithDelta(6.0, (float) $qtyTwoCart['item']->getPrice(), 0.0001);

        Mage::getResourceSingleton('catalog/product_indexer_price')->reindexProductIds($this->productIds);
        $guestRow = $this->priceIndexRow($parentId, 1, CustomerGroup::NOT_LOGGED_IN_ID);
        self::assertEqualsWithDelta(10.0, (float) $guestRow['final_price'], 0.0001);
        self::assertEqualsWithDelta(6.0, (float) $guestRow['tier_price'], 0.0001);
        self::assertEqualsWithDelta(0.0, (float) ($guestRow['group_price'] ?? 0.0), 0.0001);

        $groupRow = $this->priceIndexRow($parentId, 1, 1);
        self::assertEqualsWithDelta(10.0, (float) $groupRow['price'], 0.0001);
        self::assertEqualsWithDelta(7.0, (float) $groupRow['final_price'], 0.0001);
        self::assertEqualsWithDelta(7.0, (float) $groupRow['min_price'], 0.0001);
        self::assertEqualsWithDelta(15.0, (float) $groupRow['max_price'], 0.0001);
        self::assertEqualsWithDelta(6.0, (float) $groupRow['tier_price'], 0.0001);
        self::assertEqualsWithDelta(7.0, (float) $groupRow['group_price'], 0.0001);
    }

    public function testSwatchPriceSkipsOutOfStockVariantSharingTheSameValue(): void
    {
        $fixture = $this->createFixture([
            'duplicate_child_a_price' => 5.0,
            'duplicate_child_a_in_stock' => false,
        ]);
        $parent = $this->loadProduct((int) $fixture['parent_id']);
        $parent->setData('minimal_price', 10.0);
        $parent->setData('list_swatch_attr_id', $fixture['attribute_id']);
        $parent->setData('list_swatch_attr_values', [
            $fixture['value_a'] => 'A',
            $fixture['value_b'] => 'B',
        ]);

        Mage::helper('configurableswatches/list_price')->attachConfigurableProductChildrenPricesMapping([$parent], 1);

        $swatches = $parent->getSwatchPrices();
        self::assertIsArray($swatches);
        self::assertArrayHasKey('a', $swatches);
        self::assertArrayHasKey('b', $swatches);
        self::assertEqualsWithDelta(0.0, (float) $swatches['a']['price'], 0.0001);
        self::assertEqualsWithDelta(10.0, (float) $swatches['b']['price'], 0.0001);
    }

    public function testStoreScopedSpecialPriceIsUsedInThatStoreAndItsIndex(): void
    {
        Mage::getConfig()->setNode('default/catalog/price/scope', 1);
        Mage::app()->getStore(1)->setConfig('catalog/price/scope', 1);
        Mage::getSingleton('eav/config')->clear();

        $fixture = $this->createFixture();
        [$websiteId, $storeId] = $this->createSecondaryWebsiteStore();
        $parentId = (int) $fixture['parent_id'];
        $childAId = (int) $fixture['child_a_id'];
        foreach ($this->productIds as $productId) {
            $product = $this->loadProduct($productId, 0);
            $product->setWebsiteIds([1, $websiteId])->save();
        }

        $resource = Mage::getResourceSingleton('catalog/product_action');
        self::assertInstanceOf(ProductAction::class, $resource);
        $resource->updateAttributes([$childAId], ['special_price' => 8.5], $storeId);

        $parentStoreOne = $this->loadProduct($parentId, 1);
        $childPricesStoreOne = $this->childPriceModel($parentStoreOne)->getChildPrices($parentStoreOne);
        self::assertEqualsWithDelta(10.0, (float) $childPricesStoreOne[$childAId]['final'], 0.0001);

        $parentStoreTwo = $this->loadProduct($parentId, $storeId);
        $childPricesStoreTwo = $this->childPriceModel($parentStoreTwo)->getChildPrices($parentStoreTwo);
        self::assertEqualsWithDelta(8.5, (float) $childPricesStoreTwo[$childAId]['final'], 0.0001);

        $cartStoreOne = $this->addSelectedChildToQuote(
            $parentId,
            (int) $fixture['attribute_id'],
            (int) $fixture['value_a'],
            1.0,
            1,
        );
        self::assertEqualsWithDelta(10.0, (float) $cartStoreOne['item']->getPrice(), 0.0001);

        $cartStoreTwo = $this->addSelectedChildToQuote(
            $parentId,
            (int) $fixture['attribute_id'],
            (int) $fixture['value_a'],
            1.0,
            $storeId,
        );
        self::assertEqualsWithDelta(8.5, (float) $cartStoreTwo['item']->getPrice(), 0.0001);

        Mage::getResourceSingleton('catalog/product_indexer_price')->reindexProductIds($this->productIds);
        $rowOne = $this->priceIndexRow($parentId, 1, CustomerGroup::NOT_LOGGED_IN_ID);
        self::assertEqualsWithDelta(10.0, (float) $rowOne['final_price'], 0.0001);
        $rowTwo = $this->priceIndexRow($parentId, $websiteId, CustomerGroup::NOT_LOGGED_IN_ID);
        self::assertEqualsWithDelta(8.5, (float) $rowTwo['final_price'], 0.0001);
        self::assertEqualsWithDelta(8.5, (float) $rowTwo['min_price'], 0.0001);
    }
}
