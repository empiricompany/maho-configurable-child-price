<?php

/**
 * Price indexer coverage for child-mode columns, groups, websites, parent mode and edge cases.
 *
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 */

declare(strict_types=1);

namespace Empiricompany\ConfigurableChildPrice\Tests\Integration;

use Mage;
use Mage_Customer_Model_Group as CustomerGroup;
use MM_ConfigurableChildPrice_Helper_Data as Helper;

final class PriceIndexerIntegrationTest extends ConfigurableChildPriceTestCase
{
    public function testChildModeIndexStoresTierGroupGroupRowAndWebsiteColumns(): void
    {
        $fixture = $this->createFixture([
            'child_a_data' => [
                'group_price' => [['website_id' => 0, 'cust_group' => 1, 'price' => 7.0]],
                'tier_price' => [[
                    'website_id' => 0,
                    'cust_group' => CustomerGroup::CUST_GROUP_ALL,
                    'price_qty' => 2,
                    'price' => 9.0,
                ]],
            ],
            'child_b_data' => [
                'group_price' => [['website_id' => 0, 'cust_group' => 1, 'price' => 15.0]],
                'tier_price' => [[
                    'website_id' => 0,
                    'cust_group' => CustomerGroup::CUST_GROUP_ALL,
                    'price_qty' => 2,
                    'price' => 18.0,
                ]],
            ],
        ]);
        $parentId = (int) $fixture['parent_id'];

        Mage::getResourceSingleton('catalog/product_indexer_price')->reindexProductIds([$parentId]);

        $guest = $this->priceIndexRow($parentId, 1, CustomerGroup::NOT_LOGGED_IN_ID);
        self::assertEqualsWithDelta(10.0, (float) $guest['price'], 0.0001);
        self::assertEqualsWithDelta(10.0, (float) $guest['final_price'], 0.0001);
        self::assertEqualsWithDelta(10.0, (float) $guest['min_price'], 0.0001);
        self::assertEqualsWithDelta(20.0, (float) $guest['max_price'], 0.0001);
        self::assertEqualsWithDelta(9.0, (float) $guest['tier_price'], 0.0001);
        self::assertEqualsWithDelta(0.0, (float) ($guest['group_price'] ?? 0.0), 0.0001);

        $group = $this->priceIndexRow($parentId, 1, 1);
        self::assertEqualsWithDelta(10.0, (float) $group['price'], 0.0001);
        self::assertEqualsWithDelta(7.0, (float) $group['final_price'], 0.0001);
        self::assertEqualsWithDelta(7.0, (float) $group['min_price'], 0.0001);
        self::assertEqualsWithDelta(15.0, (float) $group['max_price'], 0.0001);
        self::assertEqualsWithDelta(9.0, (float) $group['tier_price'], 0.0001);
        self::assertEqualsWithDelta(7.0, (float) $group['group_price'], 0.0001);
    }

    public function testParentModeIndexRowKeepsCoreConfigurablePricing(): void
    {
        $this->setGlobalEnabled(true);
        $fixture = $this->createFixture([
            'parent_mode' => Helper::MODE_PARENT,
            'parent_price' => 30.0,
        ]);
        $parentId = (int) $fixture['parent_id'];

        Mage::getResourceSingleton('catalog/product_indexer_price')->reindexProductIds([$parentId]);
        $row = $this->priceIndexRow($parentId, 1, CustomerGroup::NOT_LOGGED_IN_ID);
        self::assertEqualsWithDelta(30.0, (float) $row['price'], 0.0001);
        self::assertEqualsWithDelta(30.0, (float) $row['final_price'], 0.0001);
        self::assertEqualsWithDelta(30.0, (float) $row['min_price'], 0.0001);
        self::assertEqualsWithDelta(30.0, (float) $row['max_price'], 0.0001);
        self::assertEqualsWithDelta(0.0, (float) ($row['tier_price'] ?? 0.0), 0.0001);
        self::assertEqualsWithDelta(0.0, (float) ($row['group_price'] ?? 0.0), 0.0001);
    }

    public function testAllChildrenOutOfStockFallsBackToAllChildPrices(): void
    {
        $fixture = $this->createFixture(['out_of_stock_child' => true]);
        $parentId = (int) $fixture['parent_id'];
        $this->setConfigValue('cataloginventory/options/show_out_of_stock', '1');
        foreach ([$fixture['child_a_id'], $fixture['child_b_id']] as $childId) {
            $stockItem = Mage::getModel('cataloginventory/stock_item')->loadByProduct((int) $childId);
            $stockItem->setIsInStock(false)->setQty(0)->save();
        }

        Mage::getResourceSingleton('catalog/product_indexer_price')->reindexAll();
        $row = $this->priceIndexRow($parentId, 1, CustomerGroup::NOT_LOGGED_IN_ID);
        // No child is in stock: child A(10), B(20), C(5) are all considered.
        self::assertEqualsWithDelta(5.0, (float) $row['price'], 0.0001);
        self::assertEqualsWithDelta(5.0, (float) $row['final_price'], 0.0001);
        self::assertEqualsWithDelta(5.0, (float) $row['min_price'], 0.0001);
        self::assertEqualsWithDelta(20.0, (float) $row['max_price'], 0.0001);
    }

    public function testRequiredCustomOptionAddsMinimumAndMaximumToChildModeIndex(): void
    {
        $fixture = $this->createFixture(['parent_required_option_price' => 3.0]);
        $parentId = (int) $fixture['parent_id'];

        Mage::getResourceSingleton('catalog/product_indexer_price')->reindexProductIds([$parentId]);
        $row = $this->priceIndexRow($parentId, 1, CustomerGroup::NOT_LOGGED_IN_ID);
        // Cheapest child 10 + required option 3, most expensive child 20 + option 3.
        self::assertEqualsWithDelta(13.0, (float) $row['min_price'], 0.0001);
        self::assertEqualsWithDelta(23.0, (float) $row['max_price'], 0.0001);
        self::assertEqualsWithDelta(10.0, (float) $row['final_price'], 0.0001);
    }

    public function testDatedParentCatalogRuleReindexesThroughPartialAndFullReindex(): void
    {
        $fixture = $this->createFixture();
        $parentId = (int) $fixture['parent_id'];
        $this->createDatedParentCatalogRule($parentId, '2020-01-01', '2099-12-31', 10.0);
        $indexer = Mage::getResourceSingleton('catalog/product_indexer_price');

        foreach (['partial', 'full'] as $mode) {
            if ($mode === 'partial') {
                $indexer->reindexProductIds($this->productIds);
            } else {
                $indexer->reindexAll();
            }

            $row = $this->priceIndexRow($parentId, 1, CustomerGroup::NOT_LOGGED_IN_ID);
            self::assertEqualsWithDelta(10.0, (float) $row['price'], 0.0001, $mode);
            self::assertEqualsWithDelta(9.0, (float) $row['final_price'], 0.0001, $mode);
            self::assertEqualsWithDelta(9.0, (float) $row['min_price'], 0.0001, $mode);
            self::assertEqualsWithDelta(18.0, (float) $row['max_price'], 0.0001, $mode);
        }
    }

    private function createDatedParentCatalogRule(
        int $parentId,
        string $fromDate,
        string $toDate,
        float $amount,
    ): int {
        $parent = $this->loadProduct($parentId, 0);
        $rule = Mage::getModel('catalogrule/rule')
            ->setName('CCP dated parent rule ' . bin2hex(random_bytes(4)))
            ->setIsActive(true)
            ->setFromDate($fromDate)
            ->setToDate($toDate)
            ->setWebsiteIds([1])
            ->setCustomerGroupIds([CustomerGroup::NOT_LOGGED_IN_ID])
            ->setSimpleAction('by_percent')
            ->setDiscountAmount($amount)
            ->setSortOrder(0)
            ->setStopRulesProcessing(false);
        $rule->loadPost(['conditions' => [
            '1' => [
                'type' => 'catalogrule/rule_condition_combine',
                'aggregator' => 'all',
                'value' => '1',
                'new_child' => '',
            ],
            '1--1' => [
                'type' => 'catalogrule/rule_condition_product',
                'attribute' => 'sku',
                'operator' => '==',
                'value' => (string) $parent->getSku(),
            ],
        ]]);
        $rule->save();
        $ruleId = (int) $rule->getId();
        if ($ruleId <= 0) {
            throw new \RuntimeException('Could not create the dated parent catalog rule.');
        }
        $this->catalogRuleIds[] = $ruleId;
        Mage::getResourceSingleton('catalogrule/rule')->updateRuleProductData($rule);
        \Mage_CatalogRule_Model_Rule::clearProductPriceRuleCache();

        return $ruleId;
    }
}
