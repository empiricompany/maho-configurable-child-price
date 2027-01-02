<?php

/**
 * Storefront price block, price/tier HTML config and server qty increments.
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
    public function testListingPriceBlockUsesChildPricesAndClearsInheritedPrices(): void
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

        self::assertStringNotContainsString('configurablechildprice-from', $html);
        self::assertMatchesRegularExpression('/(?<!\d)10[.,]00/u', $html);
        self::assertDoesNotMatchRegularExpression('/(?<!\d)(999|5|1|2)[.,]00/u', $html);
    }

    public function testMapModeKeepsCorePriceBoxAndHidesChildPricesFromConfig(): void
    {
        $store = Mage::app()->getStore(1);
        $configPaths = [
            'sales/msrp/enabled' => '1',
            'sales/msrp/apply_for_all' => '1',
        ];
        $originalConfig = [];
        foreach ($configPaths as $path => $value) {
            $originalConfig[$path] = $store->getConfig($path);
            $store->setConfig($path, $value);
        }
        try {
            $fixture = $this->createFixture([
                'child_a_qty_increments' => 2,
                'child_a_data' => ['tier_price' => [[
                    'website_id' => 0,
                    'cust_group' => CustomerGroup::CUST_GROUP_ALL,
                    'price_qty' => 2,
                    'price' => 9.0,
                ]]],
            ]);
            $parent = $this->loadProduct((int) $fixture['parent_id']);
            /** @var Mage_Catalog_Helper_Data $catalogHelper */
            $catalogHelper = Mage::helper('catalog');
            self::assertTrue($catalogHelper->canApplyMsrp($parent));

            $superAttributeId = $this->adapter()->fetchOne($this->adapter()->select()
                ->from($this->table('catalog/product_super_attribute'), 'product_super_attribute_id')
                ->where('product_id = ?', (int) $fixture['parent_id'])
                ->where('attribute_id = ?', (int) $fixture['attribute_id']));
            self::assertNotEmpty($superAttributeId);
            $this->adapter()->insert($this->table('catalog/product_super_attribute_pricing'), [
                'product_super_attribute_id' => (int) $superAttributeId,
                'value_index' => (int) $fixture['value_b'],
                'is_percent' => 0,
                'pricing_value' => 10.0,
            ]);

            $block = Mage::app()->getLayout()->createBlock('catalog/product_view_type_configurable');
            $block->setProduct($parent);
            $config = Mage::helper('core')->jsonDecode($block->getJsonConfig());
            self::assertIsArray($config);
            self::assertArrayNotHasKey('childPrices', $config);
            self::assertArrayNotHasKey('fromPrice', $config);
            self::assertSame(
                [(string) $fixture['child_a_id'] => 2.0],
                array_map('floatval', $config['childQtyIncrements']),
            );
            foreach ($config['attributes'] as $attributeConfig) {
                foreach ($attributeConfig['options'] as $optionConfig) {
                    self::assertEqualsWithDelta(0.0, (float) $optionConfig['price'], 0.0001);
                    self::assertEqualsWithDelta(0.0, (float) $optionConfig['oldPrice'], 0.0001);
                }
            }

            $response = new \Maho\DataObject();
            (new \MM_ConfigurableChildPrice_Model_Observer())->addConfigurableChildPriceOptions(
                new \Maho\Event\Observer([
                    'event' => new \Maho\Event([
                        'response_object' => $response,
                        'product' => $parent,
                    ]),
                ]),
            );
            self::assertNull($response->getAdditionalOptions());
        } finally {
            foreach ($originalConfig as $path => $value) {
                $store->setConfig($path, $value);
            }
        }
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
        self::assertSame(10.0, (float) $childA['percentBase']);
        self::assertSame(10.0, (float) $config['fromPrice']['percentBase']);
        self::assertArrayHasKey('priceHtml', $childA);
        self::assertMatchesRegularExpression('/(?<!\d)10[.,]00/u', $childA['priceHtml']);
        self::assertStringNotContainsString('999.00', $childA['priceHtml']);
        self::assertArrayHasKey('tierHtml', $childA);
        self::assertStringContainsString('tier-prices', $childA['tierHtml']);
        self::assertMatchesRegularExpression('/(?<!\d)9[.,]00/u', $childA['tierHtml']);

        self::assertSame([-1.0], array_map('floatval', $childA['tierPrices']));
        self::assertSame([-1.0], array_map('floatval', $childA['tierPricesInclTax']));

        $childB = $config['childPrices'][(string) $fixture['child_b_id']];
        self::assertArrayHasKey('tierHtml', $childB);
        self::assertMatchesRegularExpression('/(?<!\d)18[.,]00/u', $childB['tierHtml']);
        self::assertSame([-2.0], array_map('floatval', $childB['tierPrices']));
        self::assertSame([-2.0], array_map('floatval', $childB['tierPricesInclTax']));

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

        self::assertStringContainsString('product-pricing', $html);
        self::assertStringContainsString('increments of 2', $html);
        self::assertStringNotContainsString('increments of 3', $html);
    }

    public function testChildTierPriceHtmlUsesParentTaxClass(): void
    {
        $fixture = $this->createFixture([
            'child_a_data' => [
                'tier_price' => [[
                    'website_id' => 0,
                    'cust_group' => CustomerGroup::CUST_GROUP_ALL,
                    'price_qty' => 2,
                    'price' => 9.0,
                ]],
            ],
        ]);

        $store = Mage::app()->getStore(1);
        $config = [
            'tax/calculation/price_includes_tax' => '0',
            'tax/calculation/based_on' => 'origin',
            'tax/calculation/cross_border_trade_enabled' => '0',
            'tax/display/type' => (string) \Mage_Tax_Model_Config::DISPLAY_TYPE_INCLUDING_TAX,
            'shipping/origin/country_id' => 'US',
            'shipping/origin/region_id' => '0',
            'shipping/origin/postcode' => '*',
            'tax/weee/enable' => '0',
            'sales/msrp/enabled' => '0',
        ];
        $original = [];
        foreach ($config as $path => $value) {
            $original[$path] = $store->getConfig($path);
            $store->setConfig($path, $value);
        }

        $suffix = bin2hex(random_bytes(4));
        $classIds = [];
        $rateIds = [];
        $ruleIds = [];
        try {
            $guestClassId = (int) Mage::getModel('customer/group')->getTaxClassId(CustomerGroup::NOT_LOGGED_IN_ID);
            $classIdsWithRates = [];
            foreach ([['parent', 10], ['child', 20]] as [$label, $rateValue]) {
                $taxClass = Mage::getModel('tax/class')
                    ->setClassName('CCP Tier Tax ' . $suffix . ' ' . $label)
                    ->setClassType(\Mage_Tax_Model_Class::TAX_CLASS_TYPE_PRODUCT)
                    ->save();
                $classId = (int) $taxClass->getId();
                $classIds[] = $classId;
                $rate = Mage::getModel('tax/calculation_rate')
                    ->setCode('CCP Tier Tax Rate ' . $suffix . ' ' . $label)
                    ->setTaxCountryId('US')
                    ->setTaxRegionId(0)
                    ->setTaxPostcode('*')
                    ->setRate($rateValue)
                    ->save();
                $rateId = (int) $rate->getId();
                $rateIds[] = $rateId;
                $rule = Mage::getModel('tax/calculation_rule')
                    ->setCode('CCP Tier Tax Rule ' . $suffix . ' ' . $label)
                    ->setPriority(0)
                    ->setPosition(0)
                    ->setTaxRate([$rateId])
                    ->setTaxCustomerClass([$guestClassId])
                    ->setTaxProductClass([$classId])
                    ->save();
                $ruleIds[] = (int) $rule->getId();
                $classIdsWithRates[$label] = $classId;
            }

            $resource = Mage::getResourceSingleton('catalog/product_action');
            self::assertInstanceOf(\Mage_Catalog_Model_Resource_Product_Action::class, $resource);
            $resource->updateAttributes([(int) $fixture['parent_id']], [
                'tax_class_id' => $classIdsWithRates['parent'],
            ], 0);
            $resource->updateAttributes([
                (int) $fixture['child_a_id'],
                (int) $fixture['child_b_id'],
            ], [
                'tax_class_id' => $classIdsWithRates['child'],
            ], 0);

            $parent = $this->loadProduct((int) $fixture['parent_id']);
            $block = Mage::app()->getLayout()->createBlock('catalog/product_view_type_configurable');
            $block->setProduct($parent);
            $config = Mage::helper('core')->jsonDecode($block->getJsonConfig());
            self::assertIsArray($config);
            $tierHtml = (string) ($config['childPrices'][$fixture['child_a_id']]['tierHtml'] ?? '');
            self::assertStringContainsString('tier-prices', $tierHtml);
            self::assertMatchesRegularExpression('/(?<!\d)9[.,]90/u', $tierHtml);
            self::assertDoesNotMatchRegularExpression('/(?<!\d)10[.,]80/u', $tierHtml);
        } finally {
            try {
                $resource = Mage::getResourceSingleton('catalog/product_action');
                if ($resource instanceof \Mage_Catalog_Model_Resource_Product_Action) {
                    $resource->updateAttributes([
                        (int) $fixture['parent_id'],
                        (int) $fixture['child_a_id'],
                        (int) $fixture['child_b_id'],
                    ], ['tax_class_id' => 0], 0);
                }
                foreach (array_reverse($ruleIds) as $ruleId) {
                    Mage::getModel('tax/calculation_rule')->load($ruleId)->delete();
                }
                foreach (array_reverse($rateIds) as $rateId) {
                    Mage::getModel('tax/calculation_rate')->load($rateId)->delete();
                }
                foreach (array_reverse($classIds) as $classId) {
                    Mage::getModel('tax/class')->load($classId)->delete();
                }
            } finally {
                foreach ($original as $path => $value) {
                    $store->setConfig($path, $value);
                }
            }
        }
    }
}
