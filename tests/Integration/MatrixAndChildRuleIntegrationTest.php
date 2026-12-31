<?php

/**
 * Integration coverage for the two-attribute price matrix, child catalog rules and combined price chains.
 *
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 */

declare(strict_types=1);

namespace Empiricompany\ConfigurableChildPrice\Tests\Integration;

use Mage;
use Mage_Catalog_Model_Product as Product;
use Mage_Catalog_Model_Product_Action as ProductAction;
use Mage_Customer_Model_Group as CustomerGroup;
use Maho\DataObject;

final class MatrixAndChildRuleIntegrationTest extends ConfigurableChildPriceTestCase
{
    public function testTwoAttributeMatrixPricesAndRejectsMissingAndOutOfStockCombinations(): void
    {
        $fixture = $this->createMatrixFixture();
        $parentId = (int) $fixture['parent_id'];
        $children = $fixture['children'];
        $parent = $this->loadProduct($parentId);
        $parent->setCustomerGroupId(CustomerGroup::NOT_LOGGED_IN_ID);
        $priceModel = $this->childPriceModel($parent);

        $variantPrices = $priceModel->getVariantPriceMap($parent);
        self::assertArrayHasKey($children['Nero|S']['id'], $variantPrices);
        self::assertTrue($variantPrices[$children['Nero|S']['id']]['available']);
        self::assertArrayHasKey($children['Nero|M']['id'], $variantPrices);
        self::assertFalse($variantPrices[$children['Nero|M']['id']]['available']);

        $from = $priceModel->getFromPrice($parent);
        self::assertIsArray($from);
        self::assertEqualsWithDelta(10.0, (float) $from['final'], 0.0001);
        self::assertEqualsWithDelta(20.0, (float) $from['regular'], 0.0001);

        Mage::app()->setCurrentStore(1);
        $block = Mage::app()->getLayout()->createBlock('catalog/product_view_type_configurable');
        $block->setProduct($parent);
        $config = Mage::helper('core')->jsonDecode($block->getJsonConfig());
        self::assertIsArray($config);
        self::assertCount(2, $config['attributes']);
        self::assertCount(7, $config['childPrices']);
        self::assertEqualsWithDelta(10.0, (float) $config['fromPrice']['price'], 0.0001);
        self::assertEqualsWithDelta(20.0, (float) $config['fromPrice']['oldPrice'], 0.0001);
        self::assertArrayHasKey((string) $children['Nero|S']['id'], $config['childPrices']);
        self::assertArrayNotHasKey((string) $children['Nero|M']['id'], $config['childPrices']);
        self::assertEqualsWithDelta(
            50.0,
            (float) $config['childPrices'][(string) $children['Antracite|M']['id']]['price'],
            0.0001,
        );

        $parent->setData('minimal_price', 10.0);
        $parent->setData('list_swatch_attr_id', $fixture['color_attribute_id']);
        $parent->setData('list_swatch_attr_values', [
            $fixture['color_values']['Nero'] => 'Nero',
            $fixture['color_values']['Antracite'] => 'Antracite',
            $fixture['color_values']['Blu'] => 'Blu',
        ]);
        Mage::helper('configurableswatches/list_price')->attachConfigurableProductChildrenPricesMapping([$parent], 1);
        $swatches = $parent->getSwatchPrices();
        self::assertIsArray($swatches);
        self::assertEqualsWithDelta(0.0, (float) $swatches['nero']['price'], 0.0001);
        self::assertEqualsWithDelta(30.0, (float) $swatches['antracite']['price'], 0.0001);
        self::assertEqualsWithDelta(60.0, (float) $swatches['blu']['price'], 0.0001);

        $cart = $this->addSelectionToQuote($parentId, [
            $fixture['color_attribute_id'] => $fixture['color_values']['Nero'],
            $fixture['size_attribute_id'] => $fixture['size_values']['S'],
        ]);
        self::assertEqualsWithDelta(10.0, (float) $cart['item']->getPrice(), 0.0001);
        $simpleOption = $cart['item']->getOptionByCode('simple_product');
        self::assertNotNull($simpleOption);
        self::assertSame((string) $children['Nero|S']['id'], (string) $simpleOption->getValue());

        $cartTwo = $this->addSelectionToQuote($parentId, [
            $fixture['color_attribute_id'] => $fixture['color_values']['Antracite'],
            $fixture['size_attribute_id'] => $fixture['size_values']['M'],
        ]);
        self::assertEqualsWithDelta(50.0, (float) $cartTwo['item']->getPrice(), 0.0001);

        foreach ([['Nero', 'M'], ['Blu', 'L']] as [$colorLabel, $sizeLabel]) {
            $selectionFailed = false;
            try {
                $quote = Mage::getModel('sales/quote')->setStoreId(1);
                $quoteParent = $this->loadProduct($parentId);
                $quoteParent->setCustomerGroupId(CustomerGroup::NOT_LOGGED_IN_ID);
                $item = $quote->addProduct($quoteParent, new DataObject([
                    'qty' => 1,
                    'super_attribute' => [
                        $fixture['color_attribute_id'] => $fixture['color_values'][$colorLabel],
                        $fixture['size_attribute_id'] => $fixture['size_values'][$sizeLabel],
                    ],
                ]));
                $selectionFailed = !is_object($item);
            } catch (\Throwable $e) {
                $selectionFailed = true;
            }
            self::assertTrue($selectionFailed, $colorLabel . ' / ' . $sizeLabel . ' must not be addable to the cart.');
        }

        Mage::getResourceSingleton('catalog/product_indexer_price')->reindexProductIds($this->productIds);
        $row = $this->priceIndexRow($parentId, 1, CustomerGroup::NOT_LOGGED_IN_ID);
        self::assertEqualsWithDelta(20.0, (float) $row['price'], 0.0001);
        self::assertEqualsWithDelta(10.0, (float) $row['final_price'], 0.0001);
        self::assertEqualsWithDelta(10.0, (float) $row['min_price'], 0.0001);
    }

    public function testDownloadableChildIsAcceptedAsAllowedConfigurableType(): void
    {
        $fixture = $this->createFixture([
            'child_b_type' => \Mage_Downloadable_Model_Product_Type::TYPE_DOWNLOADABLE,
            'child_b_price' => 25.0,
        ]);
        $parent = $this->loadProduct((int) $fixture['parent_id']);
        $parent->setCustomerGroupId(CustomerGroup::NOT_LOGGED_IN_ID);
        $child = $this->loadProduct((int) $fixture['child_b_id']);

        self::assertSame(\Mage_Downloadable_Model_Product_Type::TYPE_DOWNLOADABLE, $child->getTypeId());
        $priceModel = $this->childPriceModel($parent);
        $resolved = $priceModel->getChildById((int) $fixture['child_b_id'], $parent, true);
        self::assertNotNull($resolved);
        self::assertSame((int) $fixture['child_b_id'], (int) $resolved->getId());

        $parent->addCustomOption('simple_product', (string) $fixture['child_b_id']);
        self::assertEqualsWithDelta(25.0, (float) $priceModel->getFinalPrice(null, $parent), 0.0001);
    }

    public function testChildCatalogRuleAppliesWhenSpecialIsAbsentAndIsIgnoredWhenSpecialIsLower(): void
    {
        $fixture = $this->createFixture([
            'child_a_price' => 50.0,
            'child_b_price' => 60.0,
            'child_b_data' => [
                'special_price' => 40.0,
                'special_from_date' => '2020-01-01 00:00:00',
                'special_to_date' => '2099-12-31 23:59:59',
            ],
        ]);
        $parentId = (int) $fixture['parent_id'];
        $this->addChildCatalogRule((int) $fixture['child_a_id'], 'by_fixed', 3.0);
        $this->addChildCatalogRule((int) $fixture['child_b_id'], 'by_fixed', 3.0);
        $this->loadRuleEventAreas();

        $parent = $this->loadProduct($parentId);
        $parent->setCustomerGroupId(CustomerGroup::NOT_LOGGED_IN_ID);
        $priceModel = $this->childPriceModel($parent);
        $childPrices = $priceModel->getChildPrices($parent);
        self::assertEqualsWithDelta(47.0, (float) $childPrices[$fixture['child_a_id']]['final'], 0.0001);
        self::assertEqualsWithDelta(50.0, (float) $childPrices[$fixture['child_a_id']]['regular'], 0.0001);
        self::assertEqualsWithDelta(40.0, (float) $childPrices[$fixture['child_b_id']]['final'], 0.0001);
        self::assertEqualsWithDelta(60.0, (float) $childPrices[$fixture['child_b_id']]['regular'], 0.0001);

        $from = $priceModel->getFromPrice($parent);
        self::assertIsArray($from);
        self::assertEqualsWithDelta(40.0, (float) $from['final'], 0.0001);
        self::assertEqualsWithDelta(60.0, (float) $from['regular'], 0.0001);

        $cartA = $this->addSelectedChildToQuote(
            $parentId,
            (int) $fixture['attribute_id'],
            (int) $fixture['value_a'],
        );
        self::assertEqualsWithDelta(47.0, (float) $cartA['item']->getPrice(), 0.0001);
        $cartB = $this->addSelectedChildToQuote(
            $parentId,
            (int) $fixture['attribute_id'],
            (int) $fixture['value_b'],
        );
        self::assertEqualsWithDelta(40.0, (float) $cartB['item']->getPrice(), 0.0001);

        Mage::getResourceSingleton('catalog/product_indexer_price')->reindexProductIds($this->productIds);
        $row = $this->priceIndexRow($parentId, 1, CustomerGroup::NOT_LOGGED_IN_ID);
        self::assertEqualsWithDelta(60.0, (float) $row['price'], 0.0001);
        self::assertEqualsWithDelta(40.0, (float) $row['final_price'], 0.0001);
        self::assertEqualsWithDelta(40.0, (float) $row['min_price'], 0.0001);
        self::assertEqualsWithDelta(47.0, (float) $row['max_price'], 0.0001);

        $parentAdmin = $this->loadProduct($parentId, 0);
        self::assertEqualsWithDelta(999.0, (float) $parentAdmin->getPrice(), 0.0001);
        self::assertEmpty($parentAdmin->getData('special_price'));
    }

    public function testSpecialGroupAndTierStackOnSelectedChild(): void
    {
        $fixture = $this->createFixture([
            'child_a_price' => 100.0,
            'child_a_data' => [
                'special_price' => 90.0,
                'special_from_date' => '2020-01-01 00:00:00',
                'special_to_date' => '2099-12-31 23:59:59',
                'group_price' => [['website_id' => 0, 'cust_group' => 1, 'price' => 85.0]],
                'tier_price' => [[
                    'website_id' => 0,
                    'cust_group' => CustomerGroup::CUST_GROUP_ALL,
                    'price_qty' => 2,
                    'price' => 80.0,
                ]],
            ],
            'child_b_price' => 120.0,
        ]);
        $parentId = (int) $fixture['parent_id'];

        $guestParent = $this->loadProduct($parentId);
        $guestParent->setCustomerGroupId(CustomerGroup::NOT_LOGGED_IN_ID);
        $guestModel = $this->childPriceModel($guestParent);
        $guestOne = $guestModel->getChildPrices($guestParent);
        self::assertEqualsWithDelta(90.0, (float) $guestOne[$fixture['child_a_id']]['final'], 0.0001);
        $guestTwo = $guestModel->getChildPrices($guestParent, 2.0);
        self::assertEqualsWithDelta(80.0, (float) $guestTwo[$fixture['child_a_id']]['final'], 0.0001);

        $groupParent = $this->loadProduct($parentId);
        $groupParent->setCustomerGroupId(1);
        $groupModel = $this->childPriceModel($groupParent);
        $groupOne = $groupModel->getChildPrices($groupParent);
        self::assertEqualsWithDelta(85.0, (float) $groupOne[$fixture['child_a_id']]['final'], 0.0001);
        $groupTwo = $groupModel->getChildPrices($groupParent, 2.0);
        self::assertEqualsWithDelta(80.0, (float) $groupTwo[$fixture['child_a_id']]['final'], 0.0001);

        $cartOne = $this->addSelectedChildToQuote(
            $parentId,
            (int) $fixture['attribute_id'],
            (int) $fixture['value_a'],
        );
        self::assertEqualsWithDelta(90.0, (float) $cartOne['item']->getPrice(), 0.0001);
        $cartTwo = $this->addSelectedChildToQuote(
            $parentId,
            (int) $fixture['attribute_id'],
            (int) $fixture['value_a'],
            2.0,
        );
        self::assertEqualsWithDelta(80.0, (float) $cartTwo['item']->getPrice(), 0.0001);

        Mage::getResourceSingleton('catalog/product_indexer_price')->reindexProductIds($this->productIds);
        $guestRow = $this->priceIndexRow($parentId, 1, CustomerGroup::NOT_LOGGED_IN_ID);
        self::assertEqualsWithDelta(100.0, (float) $guestRow['price'], 0.0001);
        self::assertEqualsWithDelta(90.0, (float) $guestRow['final_price'], 0.0001);
        self::assertEqualsWithDelta(90.0, (float) $guestRow['min_price'], 0.0001);
        self::assertEqualsWithDelta(120.0, (float) $guestRow['max_price'], 0.0001);
        self::assertEqualsWithDelta(80.0, (float) $guestRow['tier_price'], 0.0001);
        self::assertEqualsWithDelta(0.0, (float) ($guestRow['group_price'] ?? 0.0), 0.0001);

        $groupRow = $this->priceIndexRow($parentId, 1, 1);
        self::assertEqualsWithDelta(100.0, (float) $groupRow['price'], 0.0001);
        self::assertEqualsWithDelta(85.0, (float) $groupRow['final_price'], 0.0001);
        self::assertEqualsWithDelta(85.0, (float) $groupRow['min_price'], 0.0001);
        self::assertEqualsWithDelta(120.0, (float) $groupRow['max_price'], 0.0001);
        self::assertEqualsWithDelta(80.0, (float) $groupRow['tier_price'], 0.0001);
        self::assertEqualsWithDelta(85.0, (float) $groupRow['group_price'], 0.0001);
    }

    public function testChildCatalogRuleAndQtyIncrementsApplyTogether(): void
    {
        $fixture = $this->createFixture([
            'child_a_price' => 60.0,
            'child_a_qty_increments' => 2,
            'child_b_price' => 100.0,
        ]);
        $parentId = (int) $fixture['parent_id'];
        $this->addChildCatalogRule((int) $fixture['child_a_id'], 'by_fixed', 3.0);
        $this->loadRuleEventAreas();

        $parent = $this->loadProduct($parentId);
        $parent->setCustomerGroupId(CustomerGroup::NOT_LOGGED_IN_ID);
        $priceModel = $this->childPriceModel($parent);
        $childPrices = $priceModel->getChildPrices($parent);
        self::assertEqualsWithDelta(57.0, (float) $childPrices[$fixture['child_a_id']]['final'], 0.0001);
        self::assertEqualsWithDelta(60.0, (float) $childPrices[$fixture['child_a_id']]['regular'], 0.0001);

        $block = Mage::app()->getLayout()->createBlock('catalog/product_view_type_configurable');
        $block->setProduct($parent);
        $config = Mage::helper('core')->jsonDecode($block->getJsonConfig());
        self::assertIsArray($config);
        self::assertEqualsWithDelta(
            57.0,
            (float) $config['childPrices'][(string) $fixture['child_a_id']]['price'],
            0.0001,
        );
        self::assertEqualsWithDelta(
            2.0,
            (float) $config['childPrices'][(string) $fixture['child_a_id']]['qtyIncrements'],
            0.0001,
        );

        $failed = false;
        try {
            $this->addSelectedChildToQuote(
                $parentId,
                (int) $fixture['attribute_id'],
                (int) $fixture['value_a'],
            );
        } catch (\Throwable $e) {
            $failed = true;
        }
        self::assertTrue($failed, 'Quantity 1 must fail for the child with increments of 2.');

        $validCart = $this->addSelectedChildToQuote(
            $parentId,
            (int) $fixture['attribute_id'],
            (int) $fixture['value_a'],
            2.0,
        );
        self::assertEqualsWithDelta(57.0, (float) $validCart['item']->getPrice(), 0.0001);

        Mage::getResourceSingleton('catalog/product_indexer_price')->reindexProductIds($this->productIds);
        $row = $this->priceIndexRow($parentId, 1, CustomerGroup::NOT_LOGGED_IN_ID);
        self::assertEqualsWithDelta(60.0, (float) $row['price'], 0.0001);
        self::assertEqualsWithDelta(57.0, (float) $row['final_price'], 0.0001);
        self::assertEqualsWithDelta(57.0, (float) $row['min_price'], 0.0001);

        $parentAdmin = $this->loadProduct($parentId, 0);
        self::assertEqualsWithDelta(999.0, (float) $parentAdmin->getPrice(), 0.0001);
        self::assertEmpty($parentAdmin->getData('special_price'));
    }

    private function loadRuleEventAreas(): void
    {
        Mage::app()->loadAreaPart(
            \Mage_Core_Model_App_Area::AREA_FRONTEND,
            \Mage_Core_Model_App_Area::PART_EVENTS,
        );
        Mage::app()->loadAreaPart(
            \Mage_Core_Model_App_Area::AREA_ADMINHTML,
            \Mage_Core_Model_App_Area::PART_EVENTS,
        );
    }

    private function addChildCatalogRule(int $productId, string $operator, float $amount): int
    {
        $product = $this->loadProduct($productId, 0);
        $locale = Mage::app()->getLocale();
        $fromDate = $locale->formatDateForDb($locale->utcToStore(1)->modify('-1 day'), withTime: false);
        $rule = Mage::getModel('catalogrule/rule')
            ->setName('Configurable child price child rule ' . bin2hex(random_bytes(4)))
            ->setIsActive(true)
            ->setFromDate($fromDate)
            ->setToDate(null)
            ->setWebsiteIds([1])
            ->setCustomerGroupIds([CustomerGroup::NOT_LOGGED_IN_ID])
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
                'value' => (string) $product->getSku(),
            ],
        ]]);
        $rule->save();
        $ruleId = (int) $rule->getId();
        if ($ruleId <= 0) {
            throw new \RuntimeException('Could not create the child catalog rule.');
        }
        $this->catalogRuleIds[] = $ruleId;
        Mage::getResourceSingleton('catalogrule/rule')->updateRuleProductData($rule);
        Mage::getModel('catalogrule/rule')->applyAllRulesToProduct($productId);
        \Mage_CatalogRule_Model_Rule::clearProductPriceRuleCache();

        return $ruleId;
    }
}
