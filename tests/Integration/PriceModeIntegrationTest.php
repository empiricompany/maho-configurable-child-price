<?php

/**
 * Integration tests for child pricing, custom options and the price indexer.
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
use Maho\DataObject;

final class PriceModeIntegrationTest extends MahoTestCase
{
    /** @var list<int> */
    private array $productIds = [];

    /** @var list<int> */
    private array $catalogRuleIds = [];

    /** @var list<string> */
    private array $attributeCodes = [];

    /** @var list<int> */
    private array $websiteIds = [];

    /** @var list<int> */
    private array $storeGroupIds = [];

    /** @var list<int> */
    private array $storeIds = [];

    protected function tearDown(): void
    {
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

    public function testChildPriceModeUsesSelectedChildPriceAndIndexesCorrectOptionMaximum(): void
    {
        $fixture = $this->createFixture();

        $parent = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['parent_id']);
        $parentPriceModel = $parent->getPriceModel();
        $childA = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['child_a_id']);

        // Without a selected child the parent final price is the cheapest child final price.
        self::assertEqualsWithDelta(10.0, $parentPriceModel->getFromPrice($parent)['final'], 0.0001);

        // The parent price (999) is ignored when the selected child is passed in the buy request.
        $quote = Mage::getModel('sales/quote')->setStoreId(1);
        $quote->addProduct(
            $parent,
            new DataObject([
                'qty' => 1,
                'super_attribute' => [$fixture['attribute_id'] => $fixture['value_a']],
                'options' => [
                    $fixture['option_gift_id'] => [$fixture['gift_value_id']],
                    $fixture['option_percent_id'] => [$fixture['percent_value_id']],
                ],
            ]),
        );
        $quote->getShippingAddress()->setCountryId('US');
        $quote->collectTotals();

        $item = null;
        foreach ($quote->getAllVisibleItems() as $candidate) {
            $item = $candidate;
            break;
        }
        self::assertNotNull($item);

        // 10 + fixed 2 + 10% of the child price (1) = 13.
        self::assertEqualsWithDelta(13.0, (float) $item->getPrice(), 0.0001);
        self::assertSame((int) $parent->getId(), (int) $item->getProductId());

        // The parent price index max considers each child's own price for percentage options.
        $priceIndexer = Mage::getResourceSingleton('catalog/product_indexer_price');
        $priceIndexer->reindexProductIds($this->productIds);

        $row = $this->adapter()->fetchRow(
            $this->adapter()->select()
                ->from($this->table('catalog/product_index_price'))
                ->where('entity_id = ?', $fixture['parent_id'])
                ->where('website_id = ?', 1)
                ->where('customer_group_id = ?', CustomerGroup::NOT_LOGGED_IN_ID),
        );
        self::assertIsArray($row);
        self::assertEqualsWithDelta(10.0, (float) $row['price'], 0.0001);
        self::assertEqualsWithDelta(10.0, (float) $row['final_price'], 0.0001);
        self::assertEqualsWithDelta(10.0, (float) $row['min_price'], 0.0001);
        // Child B 20 + fixed 2 + 10% of 20 (2) = 24.
        self::assertEqualsWithDelta(24.0, (float) $row['max_price'], 0.0001);
        self::assertSame($this->childPriceMode(), Mage::helper('configurablechildprice')->getProductModeById($fixture['parent_id']));
        self::assertSame(10.0, (float) $childA->getFinalPrice());
    }

    public function testPriceBlockUsesSelectedChildWhenTheProductCarriesItsOptions(): void
    {
        $fixture = $this->createFixture();
        $parent = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['parent_id']);
        $parent->addCustomOption('simple_product', (string) $fixture['child_b_id']);

        $block = Mage::app()->getLayout()->createBlock('configurablechildprice/catalog_product_price');
        $block->setTemplate('catalog/product/price.phtml');
        $block->setProduct($parent);
        $html = $block->toHtml();

        self::assertMatchesRegularExpression('/(?<!\d)20[.,]00/u', $html);
        self::assertDoesNotMatchRegularExpression('/(?<!\d)10[.,]00/u', $html);
    }

    public function testStorefrontRejectsDisabledSelectedChildButQuoteLineKeepsItsPrice(): void
    {
        $fixture = $this->createFixture();
        $parentId = (int) $fixture['parent_id'];
        $childBId = (int) $fixture['child_b_id'];

        $resource = Mage::getResourceSingleton('catalog/product_action');
        self::assertInstanceOf(\Mage_Catalog_Model_Resource_Product_Action::class, $resource);
        $resource->updateAttributes([$childBId], ['status' => Status::STATUS_DISABLED], 0);

        $parent = Mage::getModel('catalog/product')->setStoreId(1)->load($parentId);
        $parent->setCustomerGroupId(CustomerGroup::NOT_LOGGED_IN_ID);
        $parent->addCustomOption('simple_product', (string) $childBId);
        $priceModel = Mage::helper('configurablechildprice')->getConfigurablePriceModel($parent);

        self::assertNull($priceModel->getSelectedChild($parent));
        self::assertEqualsWithDelta(10.0, $priceModel->getFinalPrice(1.0, $parent), 0.0001);
        self::assertArrayNotHasKey($childBId, $priceModel->getChildPrices($parent));
        self::assertArrayNotHasKey($childBId, $priceModel->getVariantPriceMap($parent));

        $quoteParent = Mage::getModel('catalog/product')->setStoreId(1)->load($parentId);
        $quoteParent->setCustomerGroupId(CustomerGroup::NOT_LOGGED_IN_ID);
        $quoteOption = Mage::getModel('sales/quote_item_option')
            ->setCode('simple_product')
            ->setValue((string) $childBId);
        $quoteParent->setCustomOptions(['simple_product' => $quoteOption]);
        self::assertEqualsWithDelta(20.0, $priceModel->getFinalPrice(1.0, $quoteParent), 0.0001);
    }

    public function testDisassociatedQuoteChildKeepsItsOwnPrice(): void
    {
        $fixture = $this->createFixture();
        $parentId = (int) $fixture['parent_id'];
        $childAId = (int) $fixture['child_a_id'];
        $childBId = (int) $fixture['child_b_id'];

        $childA = Mage::getModel('catalog/product')->setStoreId(0)->load($childAId);
        $childA->setPrice(100.0)->save();
        $childB = Mage::getModel('catalog/product')->setStoreId(0)->load($childBId);
        $childB->setPrice(40.0)->save();

        $parent = Mage::getModel('catalog/product')->setStoreId(1)->load($parentId);
        $parent->setCustomerGroupId(CustomerGroup::NOT_LOGGED_IN_ID);
        $quote = Mage::getModel('sales/quote')->setStoreId(1);
        $item = $quote->addProduct($parent, new DataObject([
            'qty' => 1,
            'super_attribute' => [$fixture['attribute_id'] => $fixture['value_a']],
        ]));
        self::assertInstanceOf(\Mage_Sales_Model_Quote_Item::class, $item);
        $quote->getShippingAddress()->setCountryId('US');
        $quote->collectTotals();
        $visible = $quote->getAllVisibleItems();
        self::assertNotEmpty($visible);
        $quoteItem = reset($visible);
        self::assertInstanceOf(\Mage_Sales_Model_Quote_Item::class, $quoteItem);
        self::assertEqualsWithDelta(100.0, (float) $quoteItem->getPrice(), 0.0001);
        $quote->save();
        $quoteId = (int) $quote->getId();
        self::assertGreaterThan(0, $quoteId);

        $attribute = Mage::getModel('eav/entity_attribute')->load((int) $fixture['attribute_id']);
        $replacement = Mage::getModel('catalog/product')
            ->setStoreId(0)
            ->setTypeId(ProductType::TYPE_SIMPLE)
            ->setAttributeSetId((int) $childA->getAttributeSetId())
            ->setSku('ccp-replacement-' . uniqid())
            ->setName('CCP replacement')
            ->setPrice(40.0)
            ->setWeight(1)
            ->setStatus(Status::STATUS_ENABLED)
            ->setVisibility(Visibility::VISIBILITY_BOTH)
            ->setTaxClassId(0)
            ->setWebsiteIds([1])
            ->setData((string) $attribute->getAttributeCode(), $fixture['value_a'])
            ->setStockData([
                'use_config_manage_stock' => 0,
                'manage_stock' => 1,
                'is_in_stock' => 1,
                'qty' => 100,
            ])
            ->save();
        $replacementId = (int) $replacement->getId();
        $this->productIds[] = $replacementId;
        $this->adapter()->delete(
            $this->table('catalog/product_super_link'),
            ['parent_id = ?' => $parentId, 'product_id = ?' => $childAId],
        );
        $this->adapter()->insert($this->table('catalog/product_super_link'), [
            'parent_id' => $parentId,
            'product_id' => $replacementId,
        ]);

        $reloaded = Mage::getModel('sales/quote')->setStoreId(1)->load($quoteId);
        $reloaded->getShippingAddress()->setCountryId('US');
        $reloaded->collectTotals();
        $visible = $reloaded->getAllVisibleItems();
        self::assertNotEmpty($visible);
        $reloadedItem = reset($visible);
        self::assertInstanceOf(\Mage_Sales_Model_Quote_Item::class, $reloadedItem);
        self::assertEqualsWithDelta(100.0, (float) $reloadedItem->getPrice(), 0.0001);
        self::assertNotEqualsWithDelta(40.0, (float) $reloadedItem->getPrice(), 0.0001);
        self::assertTrue((bool) $reloadedItem->getHasError());
        self::assertTrue((bool) $reloaded->getHasError());
        self::assertStringContainsString('not available', (string) $reloadedItem->getMessage());
    }

    public function testStorefrontRejectsSelectedChildNotAssignedToParentWebsite(): void
    {
        $fixture = $this->createFixture();
        $parentId = (int) $fixture['parent_id'];
        $childAId = (int) $fixture['child_a_id'];

        $this->adapter()->delete(
            $this->table('catalog/product_website'),
            ['product_id = ?' => $childAId, 'website_id = ?' => 1],
        );

        $parent = Mage::getModel('catalog/product')->setStoreId(1)->load($parentId);
        $parent->setCustomerGroupId(CustomerGroup::NOT_LOGGED_IN_ID);
        $parent->addCustomOption('simple_product', (string) $childAId);
        $priceModel = Mage::helper('configurablechildprice')->getConfigurablePriceModel($parent);

        self::assertNull($priceModel->getSelectedChild($parent));
        self::assertEqualsWithDelta(20.0, $priceModel->getFinalPrice(1.0, $parent), 0.0001);
        self::assertArrayNotHasKey($childAId, $priceModel->getChildPrices($parent));
        self::assertArrayNotHasKey($childAId, $priceModel->getVariantPriceMap($parent));
    }

    public function testStorefrontRejectsSelectedChildWithRequiredOptions(): void
    {
        $fixture = $this->createFixture();
        $parentId = (int) $fixture['parent_id'];
        $childBId = (int) $fixture['child_b_id'];

        $this->adapter()->update(
            $this->table('catalog/product'),
            ['required_options' => 1],
            ['entity_id = ?' => $childBId],
        );

        $parent = Mage::getModel('catalog/product')->setStoreId(1)->load($parentId);
        $parent->setCustomerGroupId(CustomerGroup::NOT_LOGGED_IN_ID);
        $parent->addCustomOption('simple_product', (string) $childBId);
        $priceModel = Mage::helper('configurablechildprice')->getConfigurablePriceModel($parent);

        self::assertNull($priceModel->getSelectedChild($parent));
        self::assertEqualsWithDelta(10.0, $priceModel->getFinalPrice(1.0, $parent), 0.0001);
        self::assertArrayNotHasKey($childBId, $priceModel->getChildPrices($parent));
        self::assertArrayNotHasKey($childBId, $priceModel->getVariantPriceMap($parent));
    }

    public function testListingSwatchConfigUsesCheapestChildOldPrice(): void
    {
        $fixture = $this->createFixture();
        $parent = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['parent_id']);
        // Simulate a collection row that carries index minimal_price but the parent price attribute 999.
        $parent->setData('minimal_price', 10.0);
        $parent->setData('list_swatch_attr_id', $fixture['attribute_id']);
        $parent->setData('list_swatch_attr_values', [
            $fixture['value_a'] => 'A',
            $fixture['value_b'] => 'B',
        ]);

        $response = new DataObject();
        $observer = new \Maho\Event\Observer([
            'event' => new \Maho\Event([
                'response_object' => $response,
                'product' => $parent,
            ]),
        ]);
        (new \MM_ConfigurableChildPrice_Model_Observer())->addConfigurableChildPriceOptions($observer);

        $options = $response->getAdditionalOptions();
        self::assertIsArray($options);
        self::assertEqualsWithDelta(10.0, (float) $options['productPrice'], 0.0001);
        self::assertEqualsWithDelta(10.0, (float) $options['productOldPrice'], 0.0001);

        Mage::helper('configurableswatches/list_price')->attachConfigurableProductChildrenPricesMapping([$parent], 1);
        $swatches = $parent->getSwatchPrices();
        self::assertIsArray($swatches);
        self::assertArrayHasKey('a', $swatches);
        self::assertArrayHasKey('b', $swatches);
        self::assertEqualsWithDelta(0.0, (float) $swatches['a']['price'], 0.0001);
        self::assertEqualsWithDelta(10.0, (float) $swatches['b']['price'], 0.0001);
    }

    public function testOutOfStockChildIsExcludedFromFrontendAndDoesNotSetFromPrice(): void
    {
        $fixture = $this->createFixture(['out_of_stock_child' => true]);
        $parent = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['parent_id']);

        $priceModel = $parent->getPriceModel();
        $from = $priceModel->getFromPrice($parent);
        self::assertNotNull($from);
        self::assertEqualsWithDelta(10.0, $from['final'], 0.0001);

        $childC = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['child_c_id']);
        self::assertFalse($priceModel->isChildAvailable($childC));

        $block = Mage::app()->getLayout()->createBlock('catalog/product_view_type_configurable');
        $block->setProduct($parent);
        $config = Mage::helper('core')->jsonDecode($block->getJsonConfig());
        self::assertIsArray($config);
        self::assertEqualsWithDelta(10.0, (float) $config['fromPrice']['price'], 0.0001);
        self::assertArrayNotHasKey((string) $fixture['child_c_id'], $config['childPrices']);
        self::assertArrayHasKey((string) $fixture['child_a_id'], $config['childPrices']);
        self::assertStringContainsString('%s', (string) $config['labels']['qtyIncrements']);

        $optionProducts = [];
        foreach ($config['attributes'] as $attribute) {
            foreach ($attribute['options'] as $option) {
                foreach ($option['products'] as $productId) {
                    $optionProducts[] = (int) $productId;
                }
            }
        }
        self::assertNotContains($fixture['child_c_id'], $optionProducts);

        $quote = Mage::getModel('sales/quote')->setStoreId(1);
        $failingQuote = null;
        try {
            $quote->addProduct($parent, new DataObject([
                'qty' => 1,
                'super_attribute' => [$fixture['attribute_id'] => $fixture['value_c']],
            ]));
        } catch (\Mage_Core_Exception $e) {
            $failingQuote = $e;
        }
        self::assertNotNull($failingQuote, 'Adding an out-of-stock child option must fail.');

        $priceIndexer = Mage::getResourceSingleton('catalog/product_indexer_price');
        $priceIndexer->reindexProductIds($this->productIds);
        $row = $this->adapter()->fetchRow(
            $this->adapter()->select()
                ->from($this->table('catalog/product_index_price'))
                ->where('entity_id = ?', $fixture['parent_id'])
                ->where('website_id = ?', 1)
                ->where('customer_group_id = ?', CustomerGroup::NOT_LOGGED_IN_ID),
        );
        self::assertIsArray($row);
        self::assertEqualsWithDelta(10.0, (float) $row['price'], 0.0001);
        self::assertEqualsWithDelta(10.0, (float) $row['final_price'], 0.0001);
        self::assertEqualsWithDelta(10.0, (float) $row['min_price'], 0.0001);
        self::assertEqualsWithDelta(24.0, (float) $row['max_price'], 0.0001);
    }

    public function testChildQtyIncrementsDriveCartValidationInChildMode(): void
    {
        $fixture = $this->createFixture([
            'child_a_qty_increments' => 2,
            'parent_qty_increments' => 3,
        ]);
        $parent = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['parent_id']);

        $childA = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['child_a_id']);
        self::assertEqualsWithDelta(2.0, (float) $childA->getStockItem()->getQtyIncrements(), 0.0001);

        $block = Mage::app()->getLayout()->createBlock('catalog/product_view_type_configurable');
        $block->setProduct($parent);
        $config = Mage::helper('core')->jsonDecode($block->getJsonConfig());
        self::assertIsArray($config);
        self::assertEqualsWithDelta(
            2.0,
            (float) $config['childPrices'][(string) $fixture['child_a_id']]['qtyIncrements'],
            0.0001,
        );
        self::assertArrayNotHasKey(
            'qtyIncrements',
            $config['childPrices'][(string) $fixture['child_b_id']],
        );

        $invalidException = null;
        try {
            Mage::getModel('sales/quote')->setStoreId(1)->addProduct($parent, new DataObject([
                'qty' => 1,
                'super_attribute' => [$fixture['attribute_id'] => $fixture['value_a']],
            ]));
        } catch (\Mage_Core_Exception $e) {
            $invalidException = $e;
        }
        self::assertNotNull($invalidException, 'Qty 1 must fail when the selected child uses increments of 2.');
        self::assertStringContainsString('increments of 2', $invalidException->getMessage());

        $validQuote = Mage::getModel('sales/quote')->setStoreId(1);
        $validItem = $validQuote->addProduct($parent, new DataObject([
            'qty' => 2,
            'super_attribute' => [$fixture['attribute_id'] => $fixture['value_a']],
        ]));
        self::assertIsObject($validItem);
        self::assertEqualsWithDelta(2.0, (float) $validItem->getQty(), 0.0001);

        $otherChildQuote = Mage::getModel('sales/quote')->setStoreId(1);
        $otherChildItem = $otherChildQuote->addProduct($parent, new DataObject([
            'qty' => 1,
            'super_attribute' => [$fixture['attribute_id'] => $fixture['value_b']],
        ]));
        self::assertIsObject($otherChildItem);
        self::assertEqualsWithDelta(1.0, (float) $otherChildItem->getQty(), 0.0001);

        Mage::app()->setCurrentStore(1);
        Mage::register('current_product', $parent);
        $qtyBlock = Mage::app()->getLayout()->createBlock('cataloginventory/qtyincrements');
        self::assertSame('', trim($qtyBlock->toHtml()));
        Mage::unregister('current_product');
    }

    public function testQuoteLineKeepsDisabledChildQtyIncrements(): void
    {
        $fixture = $this->createFixture([
            'child_a_qty_increments' => 2,
            'parent_qty_increments' => 3,
        ]);
        $parentId = (int) $fixture['parent_id'];
        $childAId = (int) $fixture['child_a_id'];

        $resource = Mage::getResourceSingleton('catalog/product_action');
        self::assertInstanceOf(\Mage_Catalog_Model_Resource_Product_Action::class, $resource);
        $resource->updateAttributes([$childAId], ['status' => Status::STATUS_DISABLED], 0);

        $parent = Mage::getModel('catalog/product')->setStoreId(1)->load($parentId);
        $parent->setCustomerGroupId(CustomerGroup::NOT_LOGGED_IN_ID);
        $parent->addCustomOption('simple_product', (string) $childAId);
        $storefrontStockItem = Mage::getModel('cataloginventory/stock_item')->loadByProduct($parent);
        self::assertInstanceOf(\Mage_CatalogInventory_Model_Stock_Item::class, $storefrontStockItem);
        $storefrontStockItem->setProduct($parent);
        self::assertFalse($storefrontStockItem->getQtyIncrements());

        $quoteParent = Mage::getModel('catalog/product')->setStoreId(1)->load($parentId);
        $quoteParent->setCustomerGroupId(CustomerGroup::NOT_LOGGED_IN_ID);
        $quoteOption = Mage::getModel('sales/quote_item_option')
            ->setCode('simple_product')
            ->setValue((string) $childAId);
        $quoteParent->setCustomOptions(['simple_product' => $quoteOption]);
        $quoteStockItem = Mage::getModel('cataloginventory/stock_item')->loadByProduct($quoteParent);
        self::assertInstanceOf(\Mage_CatalogInventory_Model_Stock_Item::class, $quoteStockItem);
        $quoteStockItem->setProduct($quoteParent);
        self::assertEqualsWithDelta(2.0, (float) $quoteStockItem->getQtyIncrements(), 0.0001);
    }

    public function testApiObserverUsesChildRegularPricesForVariantsInChildMode(): void
    {
        $fixture = $this->createFixture();
        $resource = Mage::getResourceSingleton('catalog/product_action');
        self::assertInstanceOf(\Mage_Catalog_Model_Resource_Product_Action::class, $resource);
        $resource->updateAttributes([(int) $fixture['child_a_id']], ['special_price' => 8.0], 1);

        $parent = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['parent_id']);
        $parent->setCustomerGroupId(\Mage_Customer_Model_Group::NOT_LOGGED_IN_ID);
        $dto = new \Mage\Catalog\Api\Product();
        $dto->variants = [
            ['id' => (int) $fixture['child_a_id'], 'price' => 12.0, 'finalPrice' => 8.0],
            ['id' => (int) $fixture['child_b_id'], 'price' => 12.0, 'finalPrice' => 20.0],
        ];
        $observer = new \Maho\Event\Observer([
            'event' => new \Maho\Event([
                'product' => $parent,
                'for_listing' => false,
                'dto' => $dto,
                'customer_group_id' => \Mage_Customer_Model_Group::NOT_LOGGED_IN_ID,
            ]),
        ]);

        (new \MM_ConfigurableChildPrice_Model_Api_Observer())->applyChildVariantPrices($observer);

        self::assertEqualsWithDelta(10.0, (float) $dto->variants[0]['price'], 0.0001);
        self::assertEqualsWithDelta(20.0, (float) $dto->variants[1]['price'], 0.0001);
        self::assertEqualsWithDelta(8.0, (float) $dto->variants[0]['finalPrice'], 0.0001);
        self::assertEqualsWithDelta(20.0, (float) $dto->variants[1]['finalPrice'], 0.0001);
        self::assertEqualsWithDelta(10.0, (float) $dto->variants[0]['referencePrice'], 0.0001);
        self::assertNull($dto->variants[1]['referencePrice']);
        self::assertEqualsWithDelta(10.0, (float) $dto->price, 0.0001);
        self::assertEqualsWithDelta(8.0, (float) $dto->finalPrice, 0.0001);
        self::assertEqualsWithDelta(8.0, (float) $dto->minimalPrice, 0.0001);
        self::assertEqualsWithDelta(8.0, (float) $dto->specialPrice, 0.0001);
        self::assertNull($dto->specialFromDate);
        self::assertNull($dto->specialToDate);
        self::assertEqualsWithDelta(10.0, (float) $dto->referencePrice, 0.0001);
        self::assertSame(20, $dto->discountPercent);
        self::assertSame([], $dto->tierPrices);
    }

    public function testDisplayedChildPricesUseUnitQuantityTierAcrossSurfaces(): void
    {
        $fixture = $this->createFixture();
        $childA = Mage::getModel('catalog/product')->setStoreId(0)->load($fixture['child_a_id']);
        $childA->setPrice(100.0)->setData('tier_price', [[
            'website_id' => 0,
            'cust_group' => \Mage_Customer_Model_Group::CUST_GROUP_ALL,
            'price_qty' => 1,
            'price' => 70.0,
        ]])->save();
        $childB = Mage::getModel('catalog/product')->setStoreId(0)->load($fixture['child_b_id']);
        $childB->setPrice(80.0)->save();

        $parent = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['parent_id']);
        $parent->setCustomerGroupId(\Mage_Customer_Model_Group::NOT_LOGGED_IN_ID);
        $priceModel = Mage::helper('configurablechildprice')->getConfigurablePriceModel($parent);
        $childPrices = $priceModel->getChildPrices($parent);
        self::assertEqualsWithDelta(70.0, (float) $childPrices[$fixture['child_a_id']]['final'], 0.0001);
        self::assertSame(
            (int) $fixture['child_a_id'],
            (int) $priceModel->getFromPriceChild($parent)?->getId(),
        );
        self::assertEqualsWithDelta(70.0, (float) $priceModel->getFromPrice($parent)['final'], 0.0001);
        self::assertEqualsWithDelta(70.0, (float) $priceModel->getVariantPriceMap($parent)[$fixture['child_a_id']]['final'], 0.0001);
        self::assertEqualsWithDelta(70.0, (float) $parent->getFinalPrice(), 0.0001);

        $block = Mage::app()->getLayout()->createBlock('catalog/product_view_type_configurable');
        $block->setProduct($parent);
        $config = Mage::helper('core')->jsonDecode($block->getJsonConfig());
        self::assertIsArray($config);
        self::assertEqualsWithDelta(70.0, (float) $config['childPrices'][$fixture['child_a_id']]['price'], 0.0001);
        self::assertEqualsWithDelta(70.0, (float) $config['fromPrice']['price'], 0.0001);

        $quoteParent = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['parent_id']);
        $quoteParent->setCustomerGroupId(\Mage_Customer_Model_Group::NOT_LOGGED_IN_ID);
        $quote = Mage::getModel('sales/quote')->setStoreId(1);
        $item = $quote->addProduct($quoteParent, new DataObject([
            'qty' => 1,
            'super_attribute' => [$fixture['attribute_id'] => $fixture['value_a']],
        ]));
        self::assertInstanceOf(\Mage_Sales_Model_Quote_Item::class, $item);
        $quote->getShippingAddress()->setCountryId('US');
        $quote->collectTotals();
        $visible = $quote->getAllVisibleItems();
        self::assertNotEmpty($visible);
        $quoteItem = reset($visible);
        self::assertInstanceOf(\Mage_Sales_Model_Quote_Item::class, $quoteItem);
        self::assertEqualsWithDelta(70.0, (float) $quoteItem->getPrice(), 0.0001);
    }

    public function testApiObserverUsesQuantityOneTierPriceForMainProduct(): void
    {
        $fixture = $this->createFixture();
        $childA = Mage::getModel('catalog/product')->setStoreId(0)->load($fixture['child_a_id']);
        $childA->setPrice(100.0)->setData('tier_price', [[
            'website_id' => 0,
            'cust_group' => \Mage_Customer_Model_Group::CUST_GROUP_ALL,
            'price_qty' => 1,
            'price' => 70.0,
        ]])->save();
        $childB = Mage::getModel('catalog/product')->setStoreId(0)->load($fixture['child_b_id']);
        $childB->setPrice(80.0)->save();

        $parent = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['parent_id']);
        $parent->setCustomerGroupId(\Mage_Customer_Model_Group::NOT_LOGGED_IN_ID);
        $dto = new \Mage\Catalog\Api\Product();
        $observer = new \Maho\Event\Observer([
            'event' => new \Maho\Event([
                'product' => $parent,
                'for_listing' => true,
                'dto' => $dto,
                'customer_group_id' => \Mage_Customer_Model_Group::NOT_LOGGED_IN_ID,
            ]),
        ]);

        (new \MM_ConfigurableChildPrice_Model_Api_Observer())->applyChildVariantPrices($observer);

        self::assertEqualsWithDelta(100.0, (float) $dto->price, 0.0001);
        self::assertEqualsWithDelta(70.0, (float) $dto->finalPrice, 0.0001);
        self::assertEqualsWithDelta(70.0, (float) $dto->minimalPrice, 0.0001);
        self::assertEqualsWithDelta(100.0, (float) $dto->referencePrice, 0.0001);
        self::assertSame(30, $dto->discountPercent);
    }

    public function testApiObserverKeepsIndexedMinimalPriceWithRequiredPaidOption(): void
    {
        $fixture = $this->createFixture();
        $parentId = (int) $fixture['parent_id'];
        $parent = Mage::getModel('catalog/product')->setStoreId(0)->load($parentId);
        $required = Mage::getModel('catalog/product_option')
            ->setTitle('Required finish')
            ->setType(\Mage_Catalog_Model_Product_Option::OPTION_TYPE_RADIO)
            ->setIsRequire(true)
            ->setSortOrder(3)
            ->setData('values', [[
                'title' => 'Required finish',
                'price' => 3.0,
                'price_type' => 'fixed',
                'sku' => '',
                'sort_order' => 0,
            ]]);
        Mage::getService('catalog/product_option')->save($parent, $required);
        Mage::getResourceSingleton('catalog/product_indexer_price')->reindexProductIds([$parentId]);

        $collection = Mage::getResourceModel('catalog/product_collection')
            ->setStoreId(1)
            ->addIdFilter([$parentId])
            ->addAttributeToSelect(['name', 'price', 'special_price', 'tax_class_id'])
            ->addPriceData();
        $model = $collection->getFirstItem();
        self::assertSame($parentId, (int) $model->getId());
        $dto = new \Mage\Catalog\Api\Product();
        $dto->type = 'configurable';
        \Mage\Catalog\Api\Product::afterLoad($dto, $model);
        self::assertEqualsWithDelta(13.0, (float) $dto->minimalPrice, 0.0001);

        $model->setCustomerGroupId(\Mage_Customer_Model_Group::NOT_LOGGED_IN_ID);
        $observer = new \Maho\Event\Observer([
            'event' => new \Maho\Event([
                'product' => $model,
                'for_listing' => true,
                'dto' => $dto,
                'customer_group_id' => \Mage_Customer_Model_Group::NOT_LOGGED_IN_ID,
            ]),
        ]);

        (new \MM_ConfigurableChildPrice_Model_Api_Observer())->applyChildVariantPrices($observer);

        self::assertEqualsWithDelta(10.0, (float) $dto->price, 0.0001);
        self::assertEqualsWithDelta(10.0, (float) $dto->finalPrice, 0.0001);
        self::assertEqualsWithDelta(13.0, (float) $dto->minimalPrice, 0.0001);
    }

    public function testApiObserverSetsMainProductPricesInChildModeForListing(): void
    {
        $fixture = $this->createFixture();
        $resource = Mage::getResourceSingleton('catalog/product_action');
        self::assertInstanceOf(\Mage_Catalog_Model_Resource_Product_Action::class, $resource);
        $resource->updateAttributes([(int) $fixture['child_a_id']], ['special_price' => 8.0], 1);

        $parent = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['parent_id']);
        $parent->setCustomerGroupId(\Mage_Customer_Model_Group::NOT_LOGGED_IN_ID);
        $dto = new \Mage\Catalog\Api\Product();
        $observer = new \Maho\Event\Observer([
            'event' => new \Maho\Event([
                'product' => $parent,
                'for_listing' => true,
                'dto' => $dto,
                'customer_group_id' => \Mage_Customer_Model_Group::NOT_LOGGED_IN_ID,
            ]),
        ]);

        (new \MM_ConfigurableChildPrice_Model_Api_Observer())->applyChildVariantPrices($observer);

        self::assertEqualsWithDelta(10.0, (float) $dto->price, 0.0001);
        self::assertEqualsWithDelta(8.0, (float) $dto->finalPrice, 0.0001);
        self::assertEqualsWithDelta(8.0, (float) $dto->specialPrice, 0.0001);
        self::assertEqualsWithDelta(10.0, (float) $dto->referencePrice, 0.0001);
        self::assertSame(20, $dto->discountPercent);
        self::assertSame([], $dto->tierPrices);
    }

    public function testApiObserverLeavesParentModeVariantPricesUntouched(): void
    {
        $fixture = $this->createFixture();
        $resource = Mage::getResourceSingleton('catalog/product_action');
        self::assertInstanceOf(\Mage_Catalog_Model_Resource_Product_Action::class, $resource);
        $resource->updateAttributes([(int) $fixture['parent_id']], [
            'configurable_child_price_mode' => \MM_ConfigurableChildPrice_Helper_Data::MODE_PARENT,
        ], 0);

        $parent = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['parent_id']);
        $parent->setCustomerGroupId(\Mage_Customer_Model_Group::NOT_LOGGED_IN_ID);
        $dto = new \Mage\Catalog\Api\Product();
        $dto->variants = [
            ['id' => (int) $fixture['child_a_id'], 'price' => 11.0, 'finalPrice' => 12.0],
            ['id' => (int) $fixture['child_b_id'], 'price' => 22.0, 'finalPrice' => 23.0],
        ];
        $observer = new \Maho\Event\Observer([
            'event' => new \Maho\Event([
                'product' => $parent,
                'for_listing' => false,
                'dto' => $dto,
                'customer_group_id' => \Mage_Customer_Model_Group::NOT_LOGGED_IN_ID,
            ]),
        ]);

        (new \MM_ConfigurableChildPrice_Model_Api_Observer())->applyChildVariantPrices($observer);

        self::assertEqualsWithDelta(11.0, (float) $dto->variants[0]['price'], 0.0001);
        self::assertEqualsWithDelta(22.0, (float) $dto->variants[1]['price'], 0.0001);
        self::assertEqualsWithDelta(12.0, (float) $dto->variants[0]['finalPrice'], 0.0001);
        self::assertEqualsWithDelta(23.0, (float) $dto->variants[1]['finalPrice'], 0.0001);
    }

    public function testFeedManagerMapperRewriteCoversCoreGenerationAndPreview(): void
    {
        $feed = Mage::getModel('feedmanager/feed')
            ->setPlatform('custom')
            ->setStoreId(1)
            ->setFileFormat('csv')
            ->setCsvColumns(json_encode([['name' => 'id', 'source_type' => 'attribute', 'source_value' => 'sku']], JSON_THROW_ON_ERROR));

        $mapper = Mage::getModel('feedmanager/mapper', $feed);
        self::assertInstanceOf(\MM_ConfigurableChildPrice_Model_FeedManager_Mapper::class, $mapper);
        self::assertSame(\Maho_FeedManager_Model_Generator::class, get_class(Mage::getModel('feedmanager/generator')));
        self::assertSame(\Maho_FeedManager_Model_Generator_Batch::class, get_class(Mage::getModel('feedmanager/generator_batch')));
        self::assertSame(['id'], \Maho_FeedManager_Model_Feed_Fields::exported($feed));

        $generator = new \Maho_FeedManager_Model_Generator();
        $samples = $generator->getSampleProducts($feed, 1);
        self::assertLessThanOrEqual(1, count($samples));
    }

    public function testFeedManagerMapperUsesChildPricesForVariantsInChildMode(): void
    {
        $fixture = $this->createFixture();
        $resource = Mage::getResourceSingleton('catalog/product_action');
        self::assertInstanceOf(\Mage_Catalog_Model_Resource_Product_Action::class, $resource);
        $resource->updateAttributes([(int) $fixture['child_a_id']], ['special_price' => 8.0], 1);

        $feed = Mage::getModel('feedmanager/feed')->setPlatform('google')->setStoreId(1)->setTaxMode('excl');
        $mapper = new \MM_ConfigurableChildPrice_Model_FeedManager_Mapper($feed);
        $mapper->setExtractGallery(false);

        $childA = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['child_a_id']);
        $rowA = $mapper->extractProductData($childA);
        self::assertEqualsWithDelta(8.0, (float) $rowA['final_price'], 0.0001);
        self::assertEqualsWithDelta(8.0, (float) $rowA['price'], 0.0001);
        self::assertEqualsWithDelta(10.0, (float) $rowA['regular_price'], 0.0001);
        self::assertEqualsWithDelta(8.0, (float) $rowA['special_price'], 0.0001);
        self::assertEqualsWithDelta(8.0, (float) $rowA['parent_price'], 0.0001);
        self::assertEqualsWithDelta(10.0, (float) $rowA['parent_regular_price'], 0.0001);
        self::assertEqualsWithDelta(8.0, (float) $rowA['parent_special_price'], 0.0001);

        $childB = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['child_b_id']);
        $rowB = $mapper->extractProductData($childB);
        self::assertEqualsWithDelta(20.0, (float) $rowB['final_price'], 0.0001);
        self::assertEqualsWithDelta(20.0, (float) $rowB['regular_price'], 0.0001);
        self::assertEmpty($rowB['special_price']);

        $pricedModel = (new \ReflectionMethod($mapper, '_withVariantPrices'))->invoke($mapper, $childA, $childA);
        self::assertEqualsWithDelta(8.0, (float) $pricedModel->getData('final_price'), 0.0001);
        self::assertEqualsWithDelta(10.0, (float) $pricedModel->getData('price'), 0.0001);
    }

    public function testFeedManagerMapperKeepsParentDeltaPricesInParentMode(): void
    {
        $fixture = $this->createFixture();
        $parentId = (int) $fixture['parent_id'];
        $resource = Mage::getResourceSingleton('catalog/product_action');
        self::assertInstanceOf(\Mage_Catalog_Model_Resource_Product_Action::class, $resource);
        $resource->updateAttributes([$parentId], [
            'configurable_child_price_mode' => \MM_ConfigurableChildPrice_Helper_Data::MODE_PARENT,
            'price' => 20.0,
            'special_price' => null,
        ], 1);

        $feed = Mage::getModel('feedmanager/feed')->setPlatform('google')->setStoreId(1)->setTaxMode('excl');
        $mapper = new \MM_ConfigurableChildPrice_Model_FeedManager_Mapper($feed);
        $mapper->setExtractGallery(false);
        $childA = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['child_a_id']);

        $row = $mapper->extractProductData($childA);

        self::assertEqualsWithDelta(20.0, (float) $row['final_price'], 0.0001);
        self::assertEqualsWithDelta(20.0, (float) $row['regular_price'], 0.0001);
        self::assertEmpty($row['special_price']);
    }

    public function testContentNegotiationRendererUsesChildPricesInChildMode(): void
    {
        $fixture = $this->createFixture();
        $resource = Mage::getResourceSingleton('catalog/product_action');
        self::assertInstanceOf(\Mage_Catalog_Model_Resource_Product_Action::class, $resource);
        $resource->updateAttributes([(int) $fixture['child_a_id']], ['special_price' => 8.0], 1);

        $parent = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['parent_id']);
        $request = new \Mage_Core_Controller_Request_Http(\Symfony\Component\HttpFoundation\Request::create(
            '/ccp-test.md',
            'GET',
            [],
            [],
            [],
            ['HTTP_ACCEPT' => 'text/markdown'],
        ));
        $request->setModuleName('catalog')->setControllerName('product')->setActionName('view');
        Mage::app()->setRequest($request);
        Mage::dispatchEvent('catalog_controller_product_init_after', ['product' => $parent]);
        Mage::register('current_product', $parent);
        Mage::register('product', $parent);
        try {
            $renderer = Mage::getModel('contentnegotiation/renderer_product');
            self::assertSame(\Maho_ContentNegotiation_Model_Renderer_Product::class, get_class($renderer));
            $markdown = (string) $renderer->render();
        } finally {
            Mage::unregister('current_product');
            Mage::unregister('product');
        }

        $childA = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['child_a_id']);
        $childB = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['child_b_id']);
        self::assertSame((string) $childA->getSku(), $this->markdownSkuForPrice($markdown, $this->markdownFormattedPrice(8.0)));
        self::assertSame((string) $childB->getSku(), $this->markdownSkuForPrice($markdown, $this->markdownFormattedPrice(20.0)));
        self::assertStringContainsString(
            '- Price: ' . $this->markdownFormattedPrice(8.0) . ' (regular price ' . $this->markdownFormattedPrice(10.0) . ')',
            $markdown,
        );
        self::assertStringNotContainsString($this->markdownFormattedPrice(999.0), $markdown);
    }

    public function testContentNegotiationRendererKeepsParentDeltaPricesInParentMode(): void
    {
        $fixture = $this->createFixture();
        $parentId = (int) $fixture['parent_id'];
        $resource = Mage::getResourceSingleton('catalog/product_action');
        self::assertInstanceOf(\Mage_Catalog_Model_Resource_Product_Action::class, $resource);
        $resource->updateAttributes([$parentId], [
            'configurable_child_price_mode' => \MM_ConfigurableChildPrice_Helper_Data::MODE_PARENT,
            'price' => 20.0,
            'special_price' => null,
        ], 1);

        $parent = Mage::getModel('catalog/product')->setStoreId(1)->load($parentId);
        Mage::register('current_product', $parent);
        Mage::register('product', $parent);
        try {
            $markdown = (string) Mage::getModel('contentnegotiation/renderer_product')->render();
        } finally {
            Mage::unregister('current_product');
            Mage::unregister('product');
        }

        $price = $this->markdownFormattedPrice(20.0);
        self::assertStringContainsString($price, $markdown);
        self::assertGreaterThanOrEqual(2, substr_count($markdown, '| ' . $price . ' |'));
    }

    public function testParentCatalogRuleAppliesToChildPriceSurfaces(): void
    {
        $fixture = $this->createFixture();
        $parentId = (int) $fixture['parent_id'];
        $this->addParentCatalogRule($parentId);
        $this->loadRuleEventAreas();

        $parent = Mage::getModel('catalog/product')->setStoreId(1)->load($parentId);
        $parent->setCustomerGroupId(CustomerGroup::NOT_LOGGED_IN_ID);
        $priceModel = Mage::helper('configurablechildprice')->getConfigurablePriceModel($parent);

        $childPrices = $priceModel->getChildPrices($parent);
        self::assertEqualsWithDelta(9.0, (float) $childPrices[$fixture['child_a_id']]['final'], 0.0001);
        self::assertEqualsWithDelta(18.0, (float) $childPrices[$fixture['child_b_id']]['final'], 0.0001);
        self::assertEqualsWithDelta(10.0, (float) $childPrices[$fixture['child_a_id']]['regular'], 0.0001);
        self::assertEqualsWithDelta(20.0, (float) $childPrices[$fixture['child_b_id']]['regular'], 0.0001);

        $from = $priceModel->getFromPrice($parent);
        self::assertIsArray($from);
        self::assertEqualsWithDelta(9.0, (float) $from['final'], 0.0001);
        self::assertEqualsWithDelta(10.0, (float) $from['regular'], 0.0001);

        $variantPrices = $priceModel->getVariantPriceMap($parent);
        self::assertEqualsWithDelta(9.0, (float) $variantPrices[$fixture['child_a_id']]['final'], 0.0001);
        self::assertEqualsWithDelta(18.0, (float) $variantPrices[$fixture['child_b_id']]['final'], 0.0001);

        $childB = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['child_b_id']);
        self::assertNotNull($childB);
        self::assertEqualsWithDelta(18.0, $priceModel->getEffectiveChildFinalPrice($parent, $childB), 0.0001);
        self::assertEqualsWithDelta(18.0, $priceModel->getChildFinalPrice($parent, null, $childB, null), 0.0001);

        $parent->addCustomOption('simple_product', (string) $fixture['child_b_id']);
        $parent->setFinalPrice(null);
        self::assertEqualsWithDelta(18.0, (float) $parent->getFinalPrice(), 0.0001);

    }

    public function testParentCatalogRuleAppliesToFrontendConfigAndStructuredData(): void
    {
        $fixture = $this->createFixture();
        $parentId = (int) $fixture['parent_id'];
        $this->addParentCatalogRule($parentId);
        $this->loadRuleEventAreas();

        Mage::app()->setCurrentStore(1);
        $parent = Mage::getModel('catalog/product')->setStoreId(1)->load($parentId);
        $parent->setCustomerGroupId(CustomerGroup::NOT_LOGGED_IN_ID);

        $block = Mage::app()->getLayout()->createBlock('catalog/product_view_type_configurable');
        $block->setProduct($parent);
        $config = Mage::helper('core')->jsonDecode($block->getJsonConfig());
        self::assertIsArray($config);
        self::assertEqualsWithDelta(9.0, (float) $config['childPrices'][$fixture['child_a_id']]['price'], 0.0001);
        self::assertEqualsWithDelta(18.0, (float) $config['childPrices'][$fixture['child_b_id']]['price'], 0.0001);
        self::assertEqualsWithDelta(9.0, (float) $config['fromPrice']['price'], 0.0001);

        $structuredBlock = Mage::app()->getLayout()->createBlock('structureddata/jsonld_product');
        $structuredBlock->setProduct($parent);
        $groupData = (new \ReflectionMethod($structuredBlock, '_getProductGroupData'))->invoke($structuredBlock, $parent);
        self::assertIsArray($groupData);
        $childA = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['child_a_id']);
        $childB = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['child_b_id']);
        $expectedBySku = [
            (string) $childA->getSku() => Mage::helper('structureddata')->formatPrice(
                Mage::helper('structureddata')->getDisplayPrice($parent, 9.0),
            ),
            (string) $childB->getSku() => Mage::helper('structureddata')->formatPrice(
                Mage::helper('structureddata')->getDisplayPrice($parent, 18.0),
            ),
        ];
        self::assertNotEmpty($groupData['hasVariant']);
        foreach ($groupData['hasVariant'] as $variant) {
            self::assertSame($expectedBySku[(string) $variant['sku']], $variant['offers']['price']);
        }
    }

    public function testParentCatalogRuleAppliesToIndexedCustomOptionMaximum(): void
    {
        $fixture = $this->createFixture();
        $parentId = (int) $fixture['parent_id'];
        $this->addParentCatalogRule($parentId);
        $this->loadRuleEventAreas();
        $priceIndexer = Mage::getResourceSingleton('catalog/product_indexer_price');

        foreach (['partial', 'full'] as $mode) {
            if ($mode === 'partial') {
                $priceIndexer->reindexProductIds([$parentId]);
            } else {
                $priceIndexer->reindexAll();
            }
            $row = $this->adapter()->fetchRow(
                $this->adapter()->select()
                    ->from($this->table('catalog/product_index_price'))
                    ->where('entity_id = ?', $parentId)
                    ->where('website_id = ?', 1)
                    ->where('customer_group_id = ?', CustomerGroup::NOT_LOGGED_IN_ID),
            );
            self::assertIsArray($row, $mode);
            // Child B final 18.0 includes the parent 10% rule, + fixed 2 + 10% of 18.0.
            $expectedMax = 18.0 + 2.0 + round(18.0 * 0.10, 4);
            self::assertEqualsWithDelta(10.0, (float) $row['price'], 0.0001, $mode);
            self::assertEqualsWithDelta(9.0, (float) $row['final_price'], 0.0001, $mode);
            self::assertEqualsWithDelta(9.0, (float) $row['min_price'], 0.0001, $mode);
            self::assertEqualsWithDelta($expectedMax, (float) $row['max_price'], 0.0001, $mode);
        }
    }

    public function testParentCatalogRuleAppliesToFeedManagerAndContentNegotiation(): void
    {
        $fixture = $this->createFixture();
        $parentId = (int) $fixture['parent_id'];
        $this->addParentCatalogRule($parentId);
        $this->loadRuleEventAreas();

        $feed = Mage::getModel('feedmanager/feed')->setPlatform('google')->setStoreId(1)->setTaxMode('excl');
        $mapper = new \MM_ConfigurableChildPrice_Model_FeedManager_Mapper($feed);
        $mapper->setExtractGallery(false);
        $childB = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['child_b_id']);
        $rowB = $mapper->extractProductData($childB);
        self::assertEqualsWithDelta(18.0, (float) $rowB['final_price'], 0.0001);
        self::assertEqualsWithDelta(18.0, (float) $rowB['price'], 0.0001);
        self::assertEqualsWithDelta(20.0, (float) $rowB['regular_price'], 0.0001);

        $parent = Mage::getModel('catalog/product')->setStoreId(1)->load($parentId);
        Mage::register('current_product', $parent);
        Mage::register('product', $parent);
        try {
            $markdown = (string) Mage::getModel('contentnegotiation/renderer_product')->render();
        } finally {
            Mage::unregister('current_product');
            Mage::unregister('product');
        }
        $childA = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['child_a_id']);
        self::assertStringContainsString(
            '| ' . $childB->getSku() . ' | ' . $this->markdownFormattedPrice(18.0) . ' |',
            $markdown,
        );
        self::assertStringContainsString(
            '| ' . $childA->getSku() . ' | ' . $this->markdownFormattedPrice(9.0) . ' |',
            $markdown,
        );
    }

    public function testFeedAndApiUsePriceHistoryReferenceWhenOverrideEnabled(): void
    {
        $fixture = $this->createFixture();
        $resource = Mage::getResourceSingleton('catalog/product_action');
        self::assertInstanceOf(\Mage_Catalog_Model_Resource_Product_Action::class, $resource);
        $resource->updateAttributes([(int) $fixture['child_a_id']], ['special_price' => 8.0], 1);

        $store = Mage::app()->getStore(1);
        $config = [
            'catalog/price_history/enabled' => '1',
            'catalog/price_history/display_mode' => 'override',
        ];
        $originalConfig = [];
        foreach ($config as $path => $value) {
            $originalConfig[$path] = $store->getConfig($path);
            $store->setConfig($path, $value);
        }
        $recorder = Mage::getSingleton('pricehistory/recorder');
        $previousFingerprints = $recorder->getComputedFingerprints();
        $recorder->saveComputedFingerprints(Mage::helper('pricehistory')->getSettingsFingerprints());
        $now = gmdate('Y-m-d H:i:s');
        $referenceRows = [];
        foreach ([(int) $fixture['parent_id'], (int) $fixture['child_a_id']] as $productId) {
            $referenceRows[] = [
                'product_id' => $productId,
                'website_id' => 1,
                'customer_group_id' => \Mage_Customer_Model_Group::NOT_LOGGED_IN_ID,
                'price' => 10.0,
                'final_price' => 8.0,
                'min_price' => 8.0,
                'is_reduced' => 1,
                'compared_price' => 8.0,
                'lowest_price' => 12.0,
                'reference_price' => 12.0,
                'discount_percent' => 33,
                'reduction_started_at' => $now,
                'period_started_at' => $now,
                'coverage_complete' => 1,
                'is_noncompliant' => 0,
                'computed_at' => $now,
            ];
        }
        foreach ($referenceRows as $referenceRow) {
            $this->adapter()->insert($this->table('pricehistory/reference'), $referenceRow);
        }

        try {
            $feed = Mage::getModel('feedmanager/feed')->setPlatform('google')->setStoreId(1)->setTaxMode('excl');
            $mapper = new \MM_ConfigurableChildPrice_Model_FeedManager_Mapper($feed);
            $mapper->setExtractGallery(false);
            $childA = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['child_a_id']);
            $rowA = $mapper->extractProductData($childA);
            self::assertEqualsWithDelta(8.0, (float) $rowA['regular_price'], 0.0001);
            self::assertEqualsWithDelta(8.0, (float) $rowA['final_price'], 0.0001);

            $parent = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['parent_id']);
            $parent->setCustomerGroupId(\Mage_Customer_Model_Group::NOT_LOGGED_IN_ID);
            $dto = new \Mage\Catalog\Api\Product();
            $dto->variants = [
                ['id' => (int) $fixture['child_a_id'], 'price' => 10.0, 'finalPrice' => 8.0],
                ['id' => (int) $fixture['child_b_id'], 'price' => 20.0, 'finalPrice' => 20.0],
            ];
            $observer = new \Maho\Event\Observer([
                'event' => new \Maho\Event([
                    'product' => $parent,
                    'for_listing' => false,
                    'dto' => $dto,
                    'customer_group_id' => \Mage_Customer_Model_Group::NOT_LOGGED_IN_ID,
                ]),
            ]);
            (new \MM_ConfigurableChildPrice_Model_Api_Observer())->applyChildVariantPrices($observer);

            self::assertEqualsWithDelta(12.0, (float) $dto->referencePrice, 0.0001);
            self::assertSame(33, $dto->discountPercent);
            self::assertNull($dto->variants[0]['referencePrice']);
            self::assertNull($dto->variants[1]['referencePrice']);

            $parent->setCustomerGroupId(\Mage_Customer_Model_Group::NOT_LOGGED_IN_ID);
            $block = Mage::app()->getLayout()->createBlock('catalog/product_view_type_configurable');
            $block->setProduct($parent);
            $config = Mage::helper('core')->jsonDecode($block->getJsonConfig());
            self::assertIsArray($config);
            self::assertEqualsWithDelta(8.0, (float) $config['fromPrice']['price'], 0.0001);
            self::assertEqualsWithDelta(12.0, (float) $config['fromPrice']['oldPrice'], 0.0001);
            self::assertEqualsWithDelta(8.0, (float) $config['childPrices'][$fixture['child_a_id']]['price'], 0.0001);
            self::assertEqualsWithDelta(8.0, (float) $config['childPrices'][$fixture['child_a_id']]['oldPrice'], 0.0001);
            self::assertNull($config['variantOldPrices'][$fixture['child_a_id']] ?? null);
            self::assertStringNotContainsString('old-price', (string) ($config['childPrices'][$fixture['child_a_id']]['priceHtml'] ?? ''));

            $response = new DataObject();
            (new \MM_ConfigurableChildPrice_Model_Observer())->addConfigurableChildPriceOptions(
                new \Maho\Event\Observer([
                    'event' => new \Maho\Event([
                        'response_object' => $response,
                        'product' => $parent,
                    ]),
                ]),
            );
            $options = $response->getAdditionalOptions();
            self::assertIsArray($options);
            self::assertEqualsWithDelta(8.0, (float) $options['productPrice'], 0.0001);
            self::assertEqualsWithDelta(8.0, (float) $options['productOldPrice'], 0.0001);
        } finally {
            $this->adapter()->delete($this->table('pricehistory/reference'), [
                'product_id IN (?)' => [(int) $fixture['parent_id'], (int) $fixture['child_a_id']],
            ]);
            $recorder->saveComputedFingerprints($previousFingerprints);
            foreach ($originalConfig as $path => $value) {
                $store->setConfig($path, $value);
            }
        }
    }

    public function testJsonLdVariantValidityUsesParentCatalogRuleEndDateWhenRuleWins(): void
    {
        $fixture = $this->createFixture();
        $parentId = (int) $fixture['parent_id'];
        $locale = Mage::app()->getLocale();
        $ruleEndDate = $locale->formatDateForDb($locale->utcToStore(1)->modify('+10 days'), withTime: false);
        $childSpecialEndDate = $locale->formatDateForDb($locale->utcToStore(1)->modify('+20 days'), withTime: false);
        $ruleId = $this->addParentCatalogRule($parentId, 'by_percent', 10.0, $ruleEndDate);
        $this->loadRuleEventAreas();

        $resource = Mage::getResourceSingleton('catalog/product_action');
        self::assertInstanceOf(\Mage_Catalog_Model_Resource_Product_Action::class, $resource);
        $resource->updateAttributes(
            [(int) $fixture['child_a_id']],
            ['special_price' => 9.5, 'special_to_date' => $childSpecialEndDate],
            0,
        );
        $resource->updateAttributes(
            [(int) $fixture['child_b_id']],
            ['special_price' => 7.0, 'special_to_date' => $childSpecialEndDate],
            0,
        );

        $parent = Mage::getModel('catalog/product')->setStoreId(1)->load($parentId);
        $parent->setCustomerGroupId(CustomerGroup::NOT_LOGGED_IN_ID);
        $block = Mage::app()->getLayout()->createBlock('structureddata/jsonld_product');
        $block->setProduct($parent);
        $groupData = (new \ReflectionMethod($block, '_getProductGroupData'))->invoke($block, $parent);
        self::assertNotEmpty($groupData['hasVariant']);

        $variantsBySku = [];
        foreach ($groupData['hasVariant'] as $variant) {
            $variantsBySku[(string) $variant['sku']] = $variant;
        }
        $childA = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['child_a_id']);
        $childB = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['child_b_id']);

        // Child A's special 9.5 ends after the parent 10% rule (9.0): the rule is the effective
        // price, so its end date is the validity of the advertised price.
        self::assertSame(
            $ruleEndDate,
            $variantsBySku[(string) $childA->getSku()]['offers']['priceValidUntil'],
        );
        // Child B's special 7.0 is lower than the parent rule, so its own validity applies.
        self::assertSame(
            $childSpecialEndDate,
            $variantsBySku[(string) $childB->getSku()]['offers']['priceValidUntil'],
        );

        // A parent rule without an end date falls back to the standard validity window.
        $rule = Mage::getModel('catalogrule/rule')->load($ruleId);
        $rule->setToDate(null)->save();
        Mage::getResourceSingleton('catalogrule/rule')->updateRuleProductData($rule);
        \Mage_CatalogRule_Model_Rule::clearProductPriceRuleCache();
        $parent = Mage::getModel('catalog/product')->setStoreId(1)->load($parentId);
        $parent->setCustomerGroupId(CustomerGroup::NOT_LOGGED_IN_ID);
        $block = Mage::app()->getLayout()->createBlock('structureddata/jsonld_product');
        $block->setProduct($parent);
        $groupData = (new \ReflectionMethod($block, '_getProductGroupData'))->invoke($block, $parent);
        $fallbackValidUntil = Mage::app()->getLocale()
            ->utcToStore(1)
            ->modify('+30 days')
            ->format(\Mage_Core_Model_Locale::DATE_FORMAT);
        foreach ($groupData['hasVariant'] as $variant) {
            if ((string) $variant['sku'] === (string) $childA->getSku()) {
                self::assertSame($fallbackValidUntil, $variant['offers']['priceValidUntil']);
                return;
            }
        }
        self::fail('Child A variant was not found in the structured data.');
    }

    public function testJsonLdUsesParentTaxClassInChildPriceMode(): void
    {
        $fixture = $this->createFixture();
        $store = Mage::app()->getStore(1);
        $config = [
            'tax/calculation/price_includes_tax' => '1',
            'tax/calculation/based_on' => 'origin',
            'tax/calculation/cross_border_trade_enabled' => '0',
            'tax/display/type' => (string) \Mage_Tax_Model_Config::DISPLAY_TYPE_EXCLUDING_TAX,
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
        $ruleIds = [];
        $rateIds = [];
        $classIds = [];
        $taxedProductIds = [
            (int) $fixture['parent_id'],
            (int) $fixture['child_a_id'],
            (int) $fixture['child_b_id'],
        ];

        try {
            $guestClassId = (int) Mage::getModel('customer/group')->getTaxClassId(CustomerGroup::NOT_LOGGED_IN_ID);
            $parentTaxClass = Mage::getModel('tax/class')
                ->setClassName('CCP Parent Tax ' . $suffix)
                ->setClassType(\Mage_Tax_Model_Class::TAX_CLASS_TYPE_PRODUCT)
                ->save();
            $parentTaxClassId = (int) $parentTaxClass->getId();
            if ($parentTaxClassId > 0) {
                $classIds[] = $parentTaxClassId;
            }
            $childTaxClass = Mage::getModel('tax/class')
                ->setClassName('CCP Child Tax ' . $suffix)
                ->setClassType(\Mage_Tax_Model_Class::TAX_CLASS_TYPE_PRODUCT)
                ->save();
            $childTaxClassId = (int) $childTaxClass->getId();
            if ($childTaxClassId > 0) {
                $classIds[] = $childTaxClassId;
            }
            foreach ([[$parentTaxClass, 10], [$childTaxClass, 20]] as [$taxClass, $rateValue]) {
                $rate = Mage::getModel('tax/calculation_rate')
                    ->setCode('CCP Tax Rate ' . $suffix . ' ' . $rateValue)
                    ->setTaxCountryId('US')
                    ->setTaxRegionId(0)
                    ->setTaxPostcode('*')
                    ->setRate($rateValue)
                    ->save();
                $rateId = (int) $rate->getId();
                if ($rateId > 0) {
                    $rateIds[] = $rateId;
                }
                $rule = Mage::getModel('tax/calculation_rule')
                    ->setCode('CCP Tax Rule ' . $suffix . ' ' . $rateValue)
                    ->setPriority(0)
                    ->setPosition(0)
                    ->setTaxRate([$rateId])
                    ->setTaxCustomerClass([$guestClassId])
                    ->setTaxProductClass([(int) $taxClass->getId()])
                    ->save();
                $ruleId = (int) $rule->getId();
                if ($ruleId > 0) {
                    $ruleIds[] = $ruleId;
                }
            }

            $resource = Mage::getResourceSingleton('catalog/product_action');
            self::assertInstanceOf(\Mage_Catalog_Model_Resource_Product_Action::class, $resource);
            $resource->updateAttributes([(int) $fixture['parent_id']], [
                'tax_class_id' => $parentTaxClassId,
            ], 0);
            $resource->updateAttributes([(int) $fixture['child_a_id'], (int) $fixture['child_b_id']], [
                'tax_class_id' => $childTaxClassId,
            ], 0);

            $parent = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['parent_id']);
            $parent->setCustomerGroupId(CustomerGroup::NOT_LOGGED_IN_ID);
            $childA = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['child_a_id']);
            $structuredHelper = Mage::helper('structureddata');
            $parentDisplayA = $structuredHelper->getDisplayPrice($parent, 10.0);
            $parentDisplayB = $structuredHelper->getDisplayPrice($parent, 20.0);
            $childTaxPrice = $structuredHelper->formatPrice($structuredHelper->getDisplayPrice($childA, 10.0));
            self::assertNotSame($structuredHelper->formatPrice($parentDisplayA), $childTaxPrice);

            $block = Mage::app()->getLayout()->createBlock('structureddata/jsonld_product');
            $block->setProduct($parent);
            $groupData = (new \ReflectionMethod($block, '_getProductGroupData'))->invoke($block, $parent);
            self::assertNotEmpty($groupData['hasVariant']);
            $offersBySku = [];
            foreach ($groupData['hasVariant'] as $variant) {
                $offersBySku[(string) $variant['sku']] = $variant['offers']['price'];
            }
            $childA = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['child_a_id']);
            $childB = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['child_b_id']);
            self::assertSame($structuredHelper->formatPrice($parentDisplayA), $offersBySku[(string) $childA->getSku()]);
            self::assertSame($structuredHelper->formatPrice($parentDisplayB), $offersBySku[(string) $childB->getSku()]);
            $prices = (new \ReflectionMethod($block, '_collectPrices'))->invoke($block, $parent);
            self::assertEqualsCanonicalizing([$parentDisplayA, $parentDisplayB], $prices);
            self::assertNotContains($structuredHelper->getDisplayPrice($childA, 10.0), $prices);
        } finally {
            try {
                $resource = Mage::getResourceSingleton('catalog/product_action');
                if ($resource instanceof \Mage_Catalog_Model_Resource_Product_Action) {
                    $resource->updateAttributes($taxedProductIds, ['tax_class_id' => 0], 0);
                }
            } finally {
                try {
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

    private function addParentCatalogRule(
        int $parentId,
        string $operator = 'by_percent',
        float $amount = 10.0,
        ?string $endDate = null,
    ): int {
        $parent = Mage::getModel('catalog/product')->setStoreId(0)->load($parentId);
        $locale = Mage::app()->getLocale();
        $fromDate = $locale->formatDateForDb($locale->utcToStore(1)->modify('-1 day'), withTime: false);
        $rule = Mage::getModel('catalogrule/rule')
            ->setName('Configurable child price test ' . bin2hex(random_bytes(4)))
            ->setIsActive(true)
            ->setFromDate($fromDate)
            ->setToDate($endDate)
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
                'value' => (string) $parent->getSku(),
            ],
        ]]);
        $rule->save();
        $ruleId = (int) $rule->getId();
        if ($ruleId <= 0) {
            throw new \RuntimeException('Could not create the parent catalog rule.');
        }
        $this->catalogRuleIds[] = $ruleId;
        Mage::getResourceSingleton('catalogrule/rule')->updateRuleProductData($rule);
        \Mage_CatalogRule_Model_Rule::clearProductPriceRuleCache();

        return $ruleId;
    }

    /**
     * @param array{
     *     out_of_stock_child?: bool,
     *     child_a_qty_increments?: float,
     *     child_b_qty_increments?: float,
     *     parent_qty_increments?: float
     * } $options
     * @return array{
     *     parent_id: int,
     *     child_a_id: int,
     *     child_b_id: int,
     *     child_c_id?: int,
     *     attribute_id: int,
     *     value_a: int,
     *     value_b: int,
     *     value_c?: int,
     *     option_gift_id: int,
     *     gift_value_id: int,
     *     option_percent_id: int,
     *     percent_value_id: int
     * }
     */
    private function createFixture(array $options = []): array
    {
        $websiteId = 1;
        $withOutOfStockChild = (bool) ($options['out_of_stock_child'] ?? false);
        $attributeCode = 'ccp_test_color_' . substr(uniqid(), -8);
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

        $stockData = static function (
            bool $inStock = true,
            ?float $qtyIncrements = null,
        ): array {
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
            10.0,
            'CCP child A',
            $stockData(true, isset($options['child_a_qty_increments']) ? (float) $options['child_a_qty_increments'] : null),
        )
            ->setData($attributeCode, $valueA)
            ->save();
        $this->productIds[] = (int) $childA->getId();
        $childB = $newProduct(
            ProductType::TYPE_SIMPLE,
            20.0,
            'CCP child B',
            $stockData(true, isset($options['child_b_qty_increments']) ? (float) $options['child_b_qty_increments'] : null),
        )
            ->setData($attributeCode, $valueB)
            ->save();
        $this->productIds[] = (int) $childB->getId();

        $childIds = [$childA->getId() => [], $childB->getId() => []];
        $childC = null;
        if ($withOutOfStockChild) {
            $childC = $newProduct(ProductType::TYPE_SIMPLE, 5.0, 'CCP child C', $stockData(false))
                ->setData($attributeCode, $valueC)
                ->save();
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
        $parent = $newProduct(ProductType::TYPE_CONFIGURABLE, 999.0, 'CCP parent', $parentStockData)
            ->setData('configurable_child_price_mode', \MM_ConfigurableChildPrice_Helper_Data::MODE_CHILD)
            ->setConfigurableAttributesData([['attribute_id' => $attributeId, 'position' => 0]])
            ->setCanSaveConfigurableAttributes(true)
            ->setConfigurableProductsData($childIds)
            ->save();
        $this->productIds[] = (int) $parent->getId();

        $optionService = Mage::getService('catalog/product_option');
        $parent = Mage::getModel('catalog/product')->setStoreId(0)->load($parent->getId());
        $gift = Mage::getModel('catalog/product_option')
            ->setTitle('Gift wrapping')
            ->setType(\Mage_Catalog_Model_Product_Option::OPTION_TYPE_CHECKBOX)
            ->setIsRequire(false)
            ->setSortOrder(1)
            ->setData('values', [[
                'title' => 'Gift wrapping',
                'price' => 2.0,
                'price_type' => 'fixed',
                'sku' => '',
                'sort_order' => 0,
            ]]);
        $gift = $optionService->save($parent, $gift);
        $giftValueIds = array_map(static fn($value): int => (int) $value->getId(), $gift->getValuesCollection()->getItems());
        $parent = Mage::getModel('catalog/product')->setStoreId(0)->load($parent->getId());
        $percent = Mage::getModel('catalog/product_option')
            ->setTitle('Premium finish')
            ->setType(\Mage_Catalog_Model_Product_Option::OPTION_TYPE_CHECKBOX)
            ->setIsRequire(false)
            ->setSortOrder(2)
            ->setData('values', [[
                'title' => 'Premium finish',
                'price' => 10.0,
                'price_type' => 'percent',
                'sku' => '',
                'sort_order' => 0,
            ]]);
        $percent = $optionService->save($parent, $percent);
        $percentValueIds = array_map(static fn($value): int => (int) $value->getId(), $percent->getValuesCollection()->getItems());

        $result = [
            'parent_id' => (int) $parent->getId(),
            'child_a_id' => (int) $childA->getId(),
            'child_b_id' => (int) $childB->getId(),
            'attribute_id' => $attributeId,
            'value_a' => $valueA,
            'value_b' => $valueB,
            'option_gift_id' => (int) $gift->getId(),
            'gift_value_id' => (int) reset($giftValueIds),
            'option_percent_id' => (int) $percent->getId(),
            'percent_value_id' => (int) reset($percentValueIds),
        ];
        if ($childC !== null) {
            $result['child_c_id'] = (int) $childC->getId();
            $result['value_c'] = $valueC;
        }
        return $result;
    }

    private function markdownFormattedPrice(float $price): string
    {
        return (string) Mage::helper('core/string')->htmlToText(
            (string) Mage::app()->getStore()->formatPrice($price, false),
        );
    }

    private function markdownSkuForPrice(string $markdown, string $formattedPrice): string
    {
        $skuIndex = null;
        foreach (explode("\n", $markdown) as $line) {
            $line = trim($line);
            if (!str_starts_with($line, '|')) {
                $skuIndex = null;
                continue;
            }
            $cells = array_map(trim(...), explode('|', trim($line, '|')));
            if ($skuIndex === null) {
                $found = array_search('SKU', $cells, true);
                if ($found !== false) {
                    $skuIndex = (int) $found;
                }
                continue;
            }
            if (isset($cells[$skuIndex + 1]) && $cells[$skuIndex + 1] === $formattedPrice) {
                return $cells[$skuIndex];
            }
        }

        return '';
    }

    private function childPriceMode(): int
    {
        return \MM_ConfigurableChildPrice_Helper_Data::MODE_CHILD;
    }
}
