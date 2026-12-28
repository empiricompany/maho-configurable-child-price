<?php

/**
 * Shared fixture and cleanup for the configurable child price integration tests.
 *
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 */

declare(strict_types=1);

namespace Empiricompany\ConfigurableChildPrice\Tests\Integration;

use Mage;
use Mage_Catalog_Model_Product as Product;
use Mage_Catalog_Model_Product_Type as ProductType;
use Mage_Catalog_Model_Product_Visibility as Visibility;
use Mage_Catalog_Model_Product_Status as Status;
use Mage_Customer_Model_Group as CustomerGroup;
use Mage_Sales_Model_Quote;
use Maho\DataObject;
use MM_ConfigurableChildPrice_Helper_Data as Helper;

abstract class ConfigurableChildPriceTestCase extends MahoTestCase
{
    /** @var list<int> */
    protected array $productIds = [];

    /** @var list<int> */
    protected array $catalogRuleIds = [];

    /** @var list<string> */
    protected array $attributeCodes = [];

    /** @var list<int> */
    protected array $websiteIds = [];

    /** @var list<int> */
    protected array $storeGroupIds = [];

    /** @var list<int> */
    protected array $storeIds = [];

    /** @var array<string, string> config path => default value to restore */
    protected array $touchedConfigPaths = [];

    protected function tearDown(): void
    {
        foreach ($this->touchedConfigPaths as $path => $defaultValue) {
            Mage::getModel('core/config')->deleteConfig($path, 'default', 0);
            Mage::app()->getStore(0)->setConfig($path, $defaultValue);
            Mage::app()->getStore(1)->setConfig($path, $defaultValue);
        }
        $this->touchedConfigPaths = [];

        foreach (array_reverse($this->catalogRuleIds) as $ruleId) {
            $rule = Mage::getModel('catalogrule/rule')->load($ruleId);
            if ($rule->getId()) {
                $rule->delete();
            }
        }
        $this->catalogRuleIds = [];
        \Mage_CatalogRule_Model_Rule::clearProductPriceRuleCache();

        if ($this->productIds !== []) {
            $this->adapter()->delete(
                $this->table('catalogrule/rule_product_price'),
                ['product_id IN (?)' => $this->productIds],
            );
        }
        foreach ($this->productIds as $productId) {
            $product = Mage::getModel('catalog/product')->setStoreId(0)->load($productId);
            if ($product->getId()) {
                $product->delete();
            }
        }
        $this->productIds = [];

        foreach (array_reverse($this->storeIds) as $storeId) {
            $this->adapter()->delete($this->table('core/store'), ['store_id = ?' => $storeId]);
        }
        $this->storeIds = [];
        foreach (array_reverse($this->storeGroupIds) as $storeGroupId) {
            $this->adapter()->delete($this->table('core/store_group'), ['group_id = ?' => $storeGroupId]);
        }
        $this->storeGroupIds = [];
        foreach (array_reverse($this->websiteIds) as $websiteId) {
            $this->adapter()->delete($this->table('core/website'), ['website_id = ?' => $websiteId]);
        }
        $this->websiteIds = [];

        if ($this->attributeCodes !== []) {
            $setup = Mage::getResourceModel('catalog/setup', 'catalog_setup');
            foreach (array_reverse($this->attributeCodes) as $attributeCode) {
                $setup->removeAttribute(Product::ENTITY, $attributeCode);
            }
            Mage::getSingleton('eav/config')->clear();
            $this->attributeCodes = [];
        }

        parent::tearDown();
    }

    /**
     * @param array{
     *     parent_mode?: int,
     *     parent_price?: float,
     *     child_a_price?: float,
     *     child_b_price?: float,
     *     out_of_stock_child?: bool,
     *     child_c_price?: float,
     *     child_a_qty_increments?: float,
     *     child_b_qty_increments?: float,
     *     parent_qty_increments?: float,
     *     child_a_data?: array<string, mixed>,
     *     child_b_data?: array<string, mixed>,
     *     child_c_data?: array<string, mixed>,
     *     parent_data?: array<string, mixed>,
     *     parent_required_option_price?: float
     * } $options
     * @return array{
     *     parent_id: int,
     *     child_a_id: int,
     *     child_b_id: int,
     *     child_c_id?: int,
     *     attribute_id: int,
     *     value_a: int,
     *     value_b: int,
     *     value_c?: int
     * }
     */
    protected function createFixture(array $options = []): array
    {
        $websiteId = 1;
        $withOutOfStockChild = (bool) ($options['out_of_stock_child'] ?? false);
        $attributeCode = 'ccp_test_color_' . strtolower(substr(uniqid(), -8));
        $this->attributeCodes[] = $attributeCode;
        $attributeValues = $withOutOfStockChild ? ['A', 'B', 'C'] : ['A', 'B'];
        Mage::getResourceModel('catalog/setup', 'catalog_setup')->addAttribute(Product::ENTITY, $attributeCode, [
            'type' => 'int',
            'input' => 'select',
            'label' => 'CCP Test Color',
            'global' => \Mage_Catalog_Model_Resource_Eav_Attribute::SCOPE_GLOBAL,
            'visible' => true,
            'is_configurable' => true,
            'user_defined' => true,
            'required' => false,
            'group' => 'General',
            'option' => ['values' => $attributeValues],
        ]);
        Mage::getSingleton('eav/config')->clear();
        $attribute = Mage::getSingleton('eav/config')->getAttribute(Product::ENTITY, $attributeCode);
        $attributeId = (int) $attribute->getId();
        $values = array_column($attribute->getSource()->getAllOptions(false), 'value', 'label');
        $valueA = (int) $values['A'];
        $valueB = (int) $values['B'];
        $valueC = $withOutOfStockChild ? (int) $values['C'] : 0;

        $stockData = static function (bool $inStock = true, ?float $qtyIncrements = null): array {
            $data = [
                'use_config_manage_stock' => 0,
                'manage_stock' => 1,
                'is_in_stock' => $inStock ? 1 : 0,
                'qty' => $inStock ? 100 : 0,
            ];
            if ($qtyIncrements !== null) {
                $data += [
                    'enable_qty_increments' => 1,
                    'use_config_enable_qty_inc' => 0,
                    'qty_increments' => $qtyIncrements,
                    'use_config_qty_increments' => 0,
                ];
            }
            return $data;
        };

        $newProduct = static function (
            string $type,
            float $price,
            string $name,
            array $productStockData,
        ) use ($websiteId): Product {
            return Mage::getModel('catalog/product')
                ->setStoreId(0)
                ->setTypeId($type)
                ->setAttributeSetId(4)
                ->setSku('ccp-it-' . uniqid())
                ->setName($name)
                ->setPrice($price)
                ->setWeight(1)
                ->setStatus(Status::STATUS_ENABLED)
                ->setVisibility(Visibility::VISIBILITY_BOTH)
                ->setTaxClassId(0)
                ->setWebsiteIds([$websiteId])
                ->setStockData($productStockData);
        };

        $childA = $newProduct(
            ProductType::TYPE_SIMPLE,
            (float) ($options['child_a_price'] ?? 10.0),
            'CCP child A',
            $stockData(true, isset($options['child_a_qty_increments']) ? (float) $options['child_a_qty_increments'] : null),
        )->setData($attributeCode, $valueA)->addData($options['child_a_data'] ?? [])->save();
        $this->productIds[] = (int) $childA->getId();

        $childB = $newProduct(
            ProductType::TYPE_SIMPLE,
            (float) ($options['child_b_price'] ?? 20.0),
            'CCP child B',
            $stockData(true, isset($options['child_b_qty_increments']) ? (float) $options['child_b_qty_increments'] : null),
        )->setData($attributeCode, $valueB)->addData($options['child_b_data'] ?? [])->save();
        $this->productIds[] = (int) $childB->getId();

        $childIds = [$childA->getId() => [], $childB->getId() => []];
        $childC = null;
        if ($withOutOfStockChild) {
            $childC = $newProduct(
                ProductType::TYPE_SIMPLE,
                (float) ($options['child_c_price'] ?? 5.0),
                'CCP child C',
                $stockData(false),
            )->setData($attributeCode, $valueC)->addData($options['child_c_data'] ?? [])->save();
            $this->productIds[] = (int) $childC->getId();
            $childIds[$childC->getId()] = [];
        }

        $parentStockData = [
            'use_config_manage_stock' => 0,
            'manage_stock' => 0,
            'is_in_stock' => 1,
            'qty' => 0,
        ];
        if (isset($options['parent_qty_increments'])) {
            $parentStockData += [
                'enable_qty_increments' => 1,
                'use_config_enable_qty_inc' => 0,
                'qty_increments' => (float) $options['parent_qty_increments'],
                'use_config_qty_increments' => 0,
            ];
        }
        $parent = $newProduct(
            ProductType::TYPE_CONFIGURABLE,
            (float) ($options['parent_price'] ?? 999.0),
            'CCP parent',
            $parentStockData,
        )
            ->setData('configurable_child_price_mode', (int) ($options['parent_mode'] ?? Helper::MODE_CHILD))
            ->addData($options['parent_data'] ?? [])
            ->setConfigurableAttributesData([['attribute_id' => $attributeId, 'position' => 0]])
            ->setCanSaveConfigurableAttributes(true)
            ->setConfigurableProductsData($childIds)
            ->save();
        $this->productIds[] = (int) $parent->getId();

        if (isset($options['parent_required_option_price'])) {
            $parent = Mage::getModel('catalog/product')->setStoreId(0)->load($parent->getId());
            $requiredOption = Mage::getModel('catalog/product_option')
                ->setTitle('Required finish')
                ->setType(\Mage_Catalog_Model_Product_Option::OPTION_TYPE_RADIO)
                ->setIsRequire(true)
                ->setSortOrder(1)
                ->setData('values', [[
                    'title' => 'Required finish',
                    'price' => (float) $options['parent_required_option_price'],
                    'price_type' => 'fixed',
                    'sku' => '',
                    'sort_order' => 0,
                ]]);
            Mage::getService('catalog/product_option')->save($parent, $requiredOption);
        }

        $result = [
            'parent_id' => (int) $parent->getId(),
            'child_a_id' => (int) $childA->getId(),
            'child_b_id' => (int) $childB->getId(),
            'attribute_id' => $attributeId,
            'value_a' => $valueA,
            'value_b' => $valueB,
        ];
        if ($childC !== null) {
            $result['child_c_id'] = (int) $childC->getId();
            $result['value_c'] = $valueC;
        }

        return $result;
    }

    protected function loadProduct(int $productId, int $storeId = 1): Product
    {
        /** @var Product $product */
        $product = Mage::getModel('catalog/product')->setStoreId($storeId)->load($productId);
        return $product;
    }

    protected function childPriceModel(Product $parent): \MM_ConfigurableChildPrice_Model_Product_Type_Configurable_Price
    {
        if ($parent->getCustomerGroupId() === null) {
            $parent->setCustomerGroupId(CustomerGroup::NOT_LOGGED_IN_ID);
        }
        /** @var \MM_ConfigurableChildPrice_Model_Product_Type_Configurable_Price $priceModel */
        $priceModel = Mage::helper('configurablechildprice')->getConfigurablePriceModel($parent);
        return $priceModel;
    }

    /**
     * @return array{quote: Mage_Sales_Model_Quote, item: Mage_Sales_Model_Quote_Item}
     */
    protected function addSelectedChildToQuote(
        int $parentId,
        int $attributeId,
        int $valueId,
        float $qty = 1.0,
        int $storeId = 1,
    ): array {
        $parent = $this->loadProduct($parentId, $storeId);
        $parent->setCustomerGroupId(CustomerGroup::NOT_LOGGED_IN_ID);
        $quote = Mage::getModel('sales/quote')->setStoreId($storeId);
        $item = $quote->addProduct($parent, new DataObject([
            'qty' => $qty,
            'super_attribute' => [$attributeId => $valueId],
        ]));
        if (!is_object($item)) {
            throw new \RuntimeException('The selected child could not be added to the quote.');
        }
        $quote->getShippingAddress()->setCountryId('US');
        $quote->collectTotals();
        /** @var \Mage_Sales_Model_Quote_Item $item */
        return ['quote' => $quote, 'item' => $item];
    }

    protected function setGlobalEnabled(bool $enabled): void
    {
        $this->setConfigValue(Helper::XML_PATH_ENABLED, $enabled ? '1' : '0');
    }

    protected function setConfigValue(string $path, string $value, string $defaultValue = '0'): void
    {
        $this->touchedConfigPaths[$path] = $defaultValue;
        Mage::getModel('core/config')->saveConfig($path, $value, 'default', 0);
        Mage::app()->getStore(0)->setConfig($path, $value);
        Mage::app()->getStore(1)->setConfig($path, $value);
    }

    /**
     * @return array{0: int, 1: int} website id and default store id
     */
    protected function createSecondaryWebsiteStore(): array
    {
        $code = 'ccp_test_' . strtolower(substr(uniqid(), -8));
        $website = Mage::getModel('core/website')
            ->setCode($code)
            ->setName('CCP Test Website')
            ->setSortOrder(99)
            ->save();
        $this->websiteIds[] = (int) $website->getId();
        $group = Mage::getModel('core/store_group')
            ->setWebsiteId((int) $website->getId())
            ->setName('CCP Test Group')
            ->setRootCategoryId((int) Mage::app()->getStore(1)->getRootCategoryId())
            ->save();
        $this->storeGroupIds[] = (int) $group->getId();
        $store = Mage::getModel('core/store')
            ->setCode($code)
            ->setWebsiteId((int) $website->getId())
            ->setGroupId((int) $group->getId())
            ->setName('CCP Test Store')
            ->setIsActive(true)
            ->setSortOrder(99)
            ->save();
        $this->storeIds[] = (int) $store->getId();
        $website->setDefaultGroupId((int) $group->getId())->save();
        $group->setDefaultStoreId((int) $store->getId())->save();
        Mage::app()->setIsSingleStoreModeAllowed(false);
        Mage::app()->reinitStores();

        return [(int) $website->getId(), (int) $store->getId()];
    }

    protected function priceIndexRow(int $productId, int $websiteId, int $customerGroupId): array
    {
        $row = $this->adapter()->fetchRow(
            $this->adapter()->select()
                ->from($this->table('catalog/product_index_price'))
                ->where('entity_id = ?', $productId)
                ->where('website_id = ?', $websiteId)
                ->where('customer_group_id = ?', $customerGroupId),
        );
        self::assertIsArray($row, sprintf(
            'No price index row for product %d website %d group %d.',
            $productId,
            $websiteId,
            $customerGroupId,
        ));
        return $row;
    }
}
