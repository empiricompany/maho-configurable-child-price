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

    public function testParentCatalogRuleUsesChildListPriceWhenChildHasGroupPrice(): void
    {
        $fixture = $this->createFixture([
            'child_a_data' => [
                'group_price' => [['website_id' => 0, 'cust_group' => 1, 'price' => 7.0]],
            ],
            'child_b_data' => [
                'group_price' => [['website_id' => 0, 'cust_group' => 1, 'price' => 15.0]],
            ],
        ]);
        $parentId = (int) $fixture['parent_id'];
        $this->createDatedParentCatalogRule($parentId, '2020-01-01', '2099-12-31', 10.0, [1]);
        $indexer = Mage::getResourceSingleton('catalog/product_indexer_price');

        foreach (['partial', 'full'] as $mode) {
            if ($mode === 'partial') {
                $indexer->reindexProductIds([$parentId]);
            } else {
                $indexer->reindexAll();
            }
            $row = $this->priceIndexRow($parentId, 1, 1);
            self::assertEqualsWithDelta(10.0, (float) $row['price'], 0.0001, $mode);
            self::assertEqualsWithDelta(7.0, (float) $row['final_price'], 0.0001, $mode);
            self::assertEqualsWithDelta(7.0, (float) $row['min_price'], 0.0001, $mode);
            self::assertEqualsWithDelta(15.0, (float) $row['max_price'], 0.0001, $mode);
            self::assertEqualsWithDelta(7.0, (float) $row['group_price'], 0.0001, $mode);
        }

        $parent = $this->loadProduct($parentId);
        $parent->setCustomerGroupId(1);
        $priceModel = $this->childPriceModel($parent);
        $childPrices = $priceModel->getChildPrices($parent);
        self::assertEqualsWithDelta(7.0, (float) $childPrices[$fixture['child_a_id']]['final'], 0.0001);
        self::assertEqualsWithDelta(15.0, (float) $childPrices[$fixture['child_b_id']]['final'], 0.0001);
        $childA = $this->loadProduct((int) $fixture['child_a_id']);
        self::assertEqualsWithDelta(7.0, $priceModel->getEffectiveChildFinalPrice($parent, $childA), 0.0001);
    }

    public function testParentCatalogRulesBatchAcrossMultipleParentsAndModes(): void
    {
        $fixtureA = $this->createFixture();
        $fixtureB = $this->createFixture();
        $parentAId = (int) $fixtureA['parent_id'];
        $parentBId = (int) $fixtureB['parent_id'];
        $this->createDatedParentCatalogRule($parentAId, '2020-01-01', '2099-12-31', 10.0);
        $this->createDatedParentCatalogRule($parentBId, '2020-01-01', '2099-12-31', 20.0);
        $indexer = Mage::getResourceSingleton('catalog/product_indexer_price');

        foreach (['partial', 'full'] as $mode) {
            if ($mode === 'partial') {
                $indexer->reindexProductIds([$parentAId, $parentBId]);
            } else {
                $indexer->reindexAll();
            }
            $rowA = $this->priceIndexRow($parentAId, 1, CustomerGroup::NOT_LOGGED_IN_ID);
            self::assertEqualsWithDelta(9.0, (float) $rowA['final_price'], 0.0001, $mode);
            self::assertEqualsWithDelta(18.0, (float) $rowA['max_price'], 0.0001, $mode);
            $rowB = $this->priceIndexRow($parentBId, 1, CustomerGroup::NOT_LOGGED_IN_ID);
            self::assertEqualsWithDelta(8.0, (float) $rowB['final_price'], 0.0001, $mode);
            self::assertEqualsWithDelta(16.0, (float) $rowB['max_price'], 0.0001, $mode);
        }
    }

    public function testParentWithoutEligibleChildrenOnOneWebsiteIsRemovedFromThatWebsiteIndex(): void
    {
        $fixture = $this->createFixture();
        [$websiteId] = $this->createSecondaryWebsiteStore();
        $parentId = (int) $fixture['parent_id'];
        $parent = $this->loadProduct($parentId, 0);
        $parent->setWebsiteIds([1, $websiteId])->save();

        Mage::getResourceSingleton('catalog/product_indexer_price')->reindexAll();

        $websiteOneRow = $this->priceIndexRow($parentId, 1, CustomerGroup::NOT_LOGGED_IN_ID);
        self::assertEqualsWithDelta(10.0, (float) $websiteOneRow['final_price'], 0.0001);
        $websiteTwoRow = $this->adapter()->fetchRow(
            $this->adapter()->select()
                ->from($this->table('catalog/product_index_price'))
                ->where('entity_id = ?', $parentId)
                ->where('website_id = ?', $websiteId)
                ->where('customer_group_id = ?', CustomerGroup::NOT_LOGGED_IN_ID),
        );
        self::assertFalse($websiteTwoRow, 'A parent without eligible children on a website must not stay in that website index.');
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

    public function testChildStockSaveReindexesParentWithoutManualReindex(): void
    {
        $this->setConfigValue('cataloginventory/options/show_out_of_stock', '1');
        $fixture = $this->createFixture();
        $parentId = (int) $fixture['parent_id'];
        $childAId = (int) $fixture['child_a_id'];

        Mage::getResourceSingleton('catalog/product_indexer_price')->reindexProductIds([$parentId]);
        $before = $this->priceIndexRow($parentId, 1, CustomerGroup::NOT_LOGGED_IN_ID);
        self::assertEqualsWithDelta(10.0, (float) $before['final_price'], 0.0001);

        /** @var \Mage_CatalogInventory_Model_Stock_Item $stockItem */
        $stockItem = Mage::getModel('cataloginventory/stock_item')->loadByProduct($childAId);
        $stockItem->setIsInStock(false)->setQty(0)->save();

        $after = $this->priceIndexRow($parentId, 1, CustomerGroup::NOT_LOGGED_IN_ID);
        self::assertEqualsWithDelta(20.0, (float) $after['price'], 0.0001);
        self::assertEqualsWithDelta(20.0, (float) $after['final_price'], 0.0001);
        self::assertEqualsWithDelta(20.0, (float) $after['min_price'], 0.0001);
        self::assertEqualsWithDelta(20.0, (float) $after['max_price'], 0.0001);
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

    /**
     * @param list<int> $customerGroupIds
     */
    public function testEqualPriorityCatalogRulesFollowRuleIdOrderAfterRelationRebuild(): void
    {
        $fixture = $this->createFixture([
            'child_a_price' => 100.0,
            'child_b_price' => 200.0,
        ]);
        $parentId = (int) $fixture['parent_id'];
        $ruleFixed = $this->createDatedParentCatalogRule(
            $parentId,
            '2020-01-01',
            '2099-12-31',
            10.0,
            [CustomerGroup::NOT_LOGGED_IN_ID],
            'by_fixed',
        );
        $rulePercent = $this->createDatedParentCatalogRule(
            $parentId,
            '2020-01-01',
            '2099-12-31',
            20.0,
            [CustomerGroup::NOT_LOGGED_IN_ID],
            'by_percent',
        );

        $rule = Mage::getModel('catalogrule/rule')->load($ruleFixed);
        Mage::getResourceSingleton('catalogrule/rule')->updateRuleProductData($rule);
        \Mage_CatalogRule_Model_Rule::clearProductPriceRuleCache();

        $rows = $this->adapter()->fetchAll($this->adapter()->select()
            ->from($this->table('catalogrule/rule_product'), ['rule_id' => 'rule_id', 'rule_product_id' => 'rule_product_id'])
            ->where('rule_id IN (?)', [$ruleFixed, $rulePercent])
            ->where('product_id = ?', $parentId));
        $idsByRule = [];
        foreach ($rows as $row) {
            $idsByRule[(int) $row['rule_id']] = (int) $row['rule_product_id'];
        }
        self::assertGreaterThan($idsByRule[$rulePercent] ?? 0, $idsByRule[$ruleFixed] ?? 0);

        Mage::getResourceSingleton('catalog/product_indexer_price')->reindexProductIds([$parentId]);
        $row = $this->priceIndexRow($parentId, 1, CustomerGroup::NOT_LOGGED_IN_ID);
        self::assertEqualsWithDelta(72.0, (float) $row['final_price'], 0.0001);
        self::assertEqualsWithDelta(152.0, (float) $row['max_price'], 0.0001);
    }

    private function createDatedParentCatalogRule(
        int $parentId,
        string $fromDate,
        string $toDate,
        float $amount,
        array $customerGroupIds = [CustomerGroup::NOT_LOGGED_IN_ID],
        string $operator = 'by_percent',
    ): int {
        $parent = $this->loadProduct($parentId, 0);
        $rule = Mage::getModel('catalogrule/rule')
            ->setName('CCP dated parent rule ' . bin2hex(random_bytes(4)))
            ->setIsActive(true)
            ->setFromDate($fromDate)
            ->setToDate($toDate)
            ->setWebsiteIds([1])
            ->setCustomerGroupIds($customerGroupIds)
            ->setSimpleAction($operator)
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
