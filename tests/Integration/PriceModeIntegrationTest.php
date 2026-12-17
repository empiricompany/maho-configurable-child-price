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

    protected function tearDown(): void
    {
        foreach ($this->productIds as $productId) {
            $product = Mage::getModel('catalog/product')->setStoreId(0)->load($productId);
            if ($product->getId()) {
                $product->delete();
            }
        }
        $this->productIds = [];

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
        self::assertStringContainsString('configurablechildprice-qty-increments', $qtyBlock->toHtml());
        Mage::unregister('current_product');
    }

    public function testParentPriceMirrorWritesFromChildPricesAndClearsSpecialPrice(): void
    {
        $fixture = $this->createFixture();
        $mirror = new \MM_ConfigurableChildPrice_Model_ParentPriceMirror();
        $parentId = (int) $fixture['parent_id'];
        $childId = (int) $fixture['child_a_id'];
        $resource = Mage::getResourceSingleton('catalog/product_action');
        self::assertInstanceOf(\Mage_Catalog_Model_Resource_Product_Action::class, $resource);
        $resource->updateAttributes([$parentId], ['price' => 999.0, 'special_price' => null], 0);

        $changed = $mirror->syncParents([$parentId]);
        self::assertContains($parentId, $changed);
        $parentAdmin = Mage::getModel('catalog/product')->setStoreId(0)->load($parentId);
        self::assertEqualsWithDelta(10.0, (float) $parentAdmin->getPrice(), 0.0001);
        self::assertEmpty($parentAdmin->getData('special_price'));

        $resource->updateAttributes([$childId], ['special_price' => 8.0], 1);
        $changed = $mirror->syncParents([$parentId]);
        self::assertContains($parentId, $changed);
        $parentStore = Mage::getModel('catalog/product')->setStoreId(1)->load($parentId);
        self::assertEqualsWithDelta(10.0, (float) $parentStore->getPrice(), 0.0001);
        self::assertEqualsWithDelta(8.0, (float) $parentStore->getData('special_price'), 0.0001);
        self::assertEmpty($parentStore->getData('special_from_date'));
        self::assertEmpty($parentStore->getData('special_to_date'));

        $resource->updateAttributes([$childId], ['special_price' => null], 1);
        $mirror->syncParents([$parentId]);
        $parentStore = Mage::getModel('catalog/product')->setStoreId(1)->load($parentId);
        self::assertEmpty($parentStore->getData('special_price'));
    }

    public function testParentPriceMirrorUsesCheapestAvailableChildAndZeroesParentWithoutEnabledChildren(): void
    {
        $fixture = $this->createFixture(['out_of_stock_child' => true]);
        $mirror = new \MM_ConfigurableChildPrice_Model_ParentPriceMirror();
        $parentId = (int) $fixture['parent_id'];

        $mirror->syncParents([$parentId]);
        $parent = Mage::getModel('catalog/product')->setStoreId(1)->load($parentId);
        self::assertEqualsWithDelta(10.0, (float) $parent->getPrice(), 0.0001);

        $resource = Mage::getResourceSingleton('catalog/product_action');
        self::assertInstanceOf(\Mage_Catalog_Model_Resource_Product_Action::class, $resource);
        $childIds = [(int) $fixture['child_a_id'], (int) $fixture['child_b_id'], (int) $fixture['child_c_id']];
        $resource->updateAttributes($childIds, ['status' => \Mage_Catalog_Model_Product_Status::STATUS_DISABLED], 1);
        $changed = $mirror->syncParents([$parentId]);
        self::assertContains($parentId, $changed);
        $parent = Mage::getModel('catalog/product')->setStoreId(1)->load($parentId);
        self::assertEqualsWithDelta(0.0, (float) $parent->getPrice(), 0.0001);
        self::assertEmpty($parent->getData('special_price'));
    }

    public function testParentPriceMirrorDoesNotChangeChildModePricing(): void
    {
        $fixture = $this->createFixture();
        $resource = Mage::getResourceSingleton('catalog/product_action');
        self::assertInstanceOf(\Mage_Catalog_Model_Resource_Product_Action::class, $resource);
        $resource->updateAttributes([(int) $fixture['child_a_id']], ['special_price' => 8.0], 1);
        (new \MM_ConfigurableChildPrice_Model_ParentPriceMirror())->syncParents([(int) $fixture['parent_id']]);

        $parent = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['parent_id']);
        self::assertEqualsWithDelta(10.0, (float) $parent->getPrice(), 0.0001);
        self::assertEqualsWithDelta(8.0, (float) $parent->getData('special_price'), 0.0001);
        $quote = Mage::getModel('sales/quote')->setStoreId(1);
        $item = $quote->addProduct($parent, new DataObject([
            'qty' => 1,
            'super_attribute' => [$fixture['attribute_id'] => $fixture['value_b']],
        ]));
        self::assertIsObject($item);
        $quote->getShippingAddress()->setCountryId('US');
        $quote->collectTotals();
        self::assertEqualsWithDelta(20.0, (float) $item->getPrice(), 0.0001);
    }

    public function testParentPriceMirrorSkipsParentPriceMode(): void
    {
        $fixture = $this->createFixture();
        $parentId = (int) $fixture['parent_id'];
        $resource = Mage::getResourceSingleton('catalog/product_action');
        self::assertInstanceOf(\Mage_Catalog_Model_Resource_Product_Action::class, $resource);
        $resource->updateAttributes([$parentId], [
            'configurable_child_price_mode' => \MM_ConfigurableChildPrice_Helper_Data::MODE_PARENT,
            'price' => 999.0,
            'special_price' => null,
        ], 0);

        $changed = (new \MM_ConfigurableChildPrice_Model_ParentPriceMirror())->syncParents([
            $parentId,
            (int) $fixture['child_a_id'],
        ]);
        self::assertSame([], $changed);
        $parent = Mage::getModel('catalog/product')->setStoreId(0)->load($parentId);
        self::assertEqualsWithDelta(999.0, (float) $parent->getPrice(), 0.0001);
        self::assertEmpty($parent->getData('special_price'));
    }

    public function testParentPriceMirrorWritesEachWebsiteFromItsOwnChildPrices(): void
    {
        Mage::getConfig()->setNode('default/catalog/price/scope', 1);
        Mage::app()->getStore(1)->setConfig('catalog/price/scope', 1);
        Mage::getSingleton('eav/config')->clear();
        $fixture = $this->createFixture();
        [$websiteId, $storeId] = $this->createSecondaryWebsiteStore();
        $websiteIds = [1, $websiteId];
        foreach ([$fixture['parent_id'], $fixture['child_a_id'], $fixture['child_b_id']] as $productId) {
            $product = Mage::getModel('catalog/product')->setStoreId(0)->load($productId);
            $product->setWebsiteIds($websiteIds)->save();
        }

        $resource = Mage::getResourceSingleton('catalog/product_action');
        self::assertInstanceOf(\Mage_Catalog_Model_Resource_Product_Action::class, $resource);
        $resource->updateAttributes([(int) $fixture['child_a_id']], ['special_price' => 8.0], 1);
        $resource->updateAttributes([(int) $fixture['child_a_id']], ['special_price' => 7.5], $storeId);
        (new \MM_ConfigurableChildPrice_Model_ParentPriceMirror())->syncParents([(int) $fixture['parent_id']]);

        $storeOne = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['parent_id']);
        self::assertEqualsWithDelta(10.0, (float) $storeOne->getPrice(), 0.0001);
        self::assertEqualsWithDelta(8.0, (float) $storeOne->getData('special_price'), 0.0001);
        $storeTwo = Mage::getModel('catalog/product')->setStoreId($storeId)->load($fixture['parent_id']);
        self::assertEqualsWithDelta(10.0, (float) $storeTwo->getPrice(), 0.0001);
        self::assertEqualsWithDelta(7.5, (float) $storeTwo->getData('special_price'), 0.0001);
        $admin = Mage::getModel('catalog/product')->setStoreId(0)->load($fixture['parent_id']);
        self::assertEqualsWithDelta(8.0, (float) $admin->getData('special_price'), 0.0001);
    }

    public function testSavingChildSpecialPriceRefreshesMirroredParentPrice(): void
    {
        $fixture = $this->createFixture();
        $parentId = (int) $fixture['parent_id'];
        $child = Mage::getModel('catalog/product')->setStoreId(0)->load($fixture['child_a_id']);
        $child->setSpecialPrice(8.0)->setSpecialFromDate(null)->setSpecialToDate(null)->save();

        $parent = Mage::getModel('catalog/product')->setStoreId(0)->load($parentId);
        self::assertEqualsWithDelta(10.0, (float) $parent->getPrice(), 0.0001);
        self::assertEqualsWithDelta(8.0, (float) $parent->getData('special_price'), 0.0001);

        $child = Mage::getModel('catalog/product')->setStoreId(0)->load($fixture['child_a_id']);
        $child->setSpecialPrice(null)->setSpecialFromDate(null)->setSpecialToDate(null)->save();
        $parent = Mage::getModel('catalog/product')->setStoreId(0)->load($parentId);
        self::assertEmpty($parent->getData('special_price'));
    }

    public function testStockSaveRefreshesMirroredParentPrice(): void
    {
        $fixture = $this->createFixture(['out_of_stock_child' => true]);
        $parentId = (int) $fixture['parent_id'];
        $stockItem = Mage::getModel('cataloginventory/stock_item')->loadByProduct((int) $fixture['child_c_id']);
        $stockItem->setIsInStock(true)->setQty(100)->save();
        $parent = Mage::getModel('catalog/product')->setStoreId(0)->load($parentId);
        self::assertEqualsWithDelta(5.0, (float) $parent->getPrice(), 0.0001);

        $stockItem->setIsInStock(false)->setQty(0)->save();
        $parent = Mage::getModel('catalog/product')->setStoreId(0)->load($parentId);
        self::assertEqualsWithDelta(10.0, (float) $parent->getPrice(), 0.0001);
    }

    public function testPriceReindexRefreshesMirroredParentPrice(): void
    {
        $fixture = $this->createFixture();
        $parentId = (int) $fixture['parent_id'];
        $resource = Mage::getResourceSingleton('catalog/product_action');
        self::assertInstanceOf(\Mage_Catalog_Model_Resource_Product_Action::class, $resource);
        $resource->updateAttributes([(int) $fixture['child_a_id']], ['special_price' => 8.0], 1);
        $resource->updateAttributes([$parentId], ['price' => 999.0, 'special_price' => null], 1);
        Mage::getResourceSingleton('catalog/product_indexer_price')->reindexProductIds([$parentId]);

        $parent = Mage::getModel('catalog/product')->setStoreId(0)->load($parentId);
        self::assertEqualsWithDelta(10.0, (float) $parent->getPrice(), 0.0001);
        self::assertEqualsWithDelta(8.0, (float) $parent->getData('special_price'), 0.0001);
    }

    public function testApiObserverUsesChildRegularPricesForVariantsInChildMode(): void
    {
        $fixture = $this->createFixture();
        $resource = Mage::getResourceSingleton('catalog/product_action');
        self::assertInstanceOf(\Mage_Catalog_Model_Resource_Product_Action::class, $resource);
        $resource->updateAttributes([(int) $fixture['child_a_id']], ['special_price' => 8.0], 1);

        $parent = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['parent_id']);
        $parent->setCustomerGroupId(\Mage_Customer_Model_Group::NOT_LOGGED_IN_ID);
        $dto = new \stdClass();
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
        $dto = new \stdClass();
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
        $generator->generatePreview($feed, 1);
        $generatorMapper = (new \ReflectionProperty(\Maho_FeedManager_Model_Generator::class, '_mapper'))->getValue($generator);
        self::assertInstanceOf(\MM_ConfigurableChildPrice_Model_FeedManager_Mapper::class, $generatorMapper);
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
        Mage::register('current_product', $parent);
        Mage::register('product', $parent);
        try {
            $renderer = Mage::getModel('contentnegotiation/renderer_product');
            self::assertInstanceOf(\MM_ConfigurableChildPrice_Model_ContentNegotiation_Renderer_Product::class, $renderer);
            $markdown = (string) $renderer->render();
        } finally {
            Mage::unregister('current_product');
            Mage::unregister('product');
        }

        $childA = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['child_a_id']);
        $childB = Mage::getModel('catalog/product')->setStoreId(1)->load($fixture['child_b_id']);
        self::assertSame((string) $childA->getSku(), $this->markdownSkuForPrice($markdown, $this->markdownFormattedPrice(8.0)));
        self::assertSame((string) $childB->getSku(), $this->markdownSkuForPrice($markdown, $this->markdownFormattedPrice(20.0)));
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
        $childB = $newProduct(
            ProductType::TYPE_SIMPLE,
            20.0,
            'CCP child B',
            $stockData(true, isset($options['child_b_qty_increments']) ? (float) $options['child_b_qty_increments'] : null),
        )
            ->setData($attributeCode, $valueB)
            ->save();
        $this->productIds[] = (int) $childA->getId();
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

    /**
     * @return array{0: int, 1: int} website id and default store id
     */
    private function createSecondaryWebsiteStore(): array
    {
        $code = 'ccp_mirror_' . strtolower(substr(uniqid(), -8));
        $website = Mage::getModel('core/website')
            ->setCode($code)
            ->setName('CCP Mirror Website')
            ->setSortOrder(99)
            ->save();
        $group = Mage::getModel('core/store_group')
            ->setWebsiteId((int) $website->getId())
            ->setName('CCP Mirror Group')
            ->setRootCategoryId((int) Mage::app()->getStore(1)->getRootCategoryId())
            ->save();
        $store = Mage::getModel('core/store')
            ->setCode($code)
            ->setWebsiteId((int) $website->getId())
            ->setGroupId((int) $group->getId())
            ->setName('CCP Mirror Store')
            ->setIsActive(true)
            ->setSortOrder(99)
            ->save();
        $website->setDefaultGroupId((int) $group->getId())->save();
        $group->setDefaultStoreId((int) $store->getId())->save();
        Mage::app()->setIsSingleStoreModeAllowed(false);
        Mage::app()->reinitStores();

        return [(int) $website->getId(), (int) $store->getId()];
    }

    private function childPriceMode(): int
    {
        return \MM_ConfigurableChildPrice_Helper_Data::MODE_CHILD;
    }
}
