<?php

/**
 * Observer coverage: cache invalidation on child save, config changes and indexer dependencies.
 *
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 */

declare(strict_types=1);

namespace Empiricompany\ConfigurableChildPrice\Tests\Integration;

use Mage;
use Mage_Catalog_Model_Resource_Product_Action as ProductAction;
use Maho\Event;
use Maho\Event\Observer;
use MM_ConfigurableChildPrice_Helper_Data as Helper;
use MM_ConfigurableChildPrice_Model_Observer as PackageObserver;
use MM_ConfigurableChildPrice_Model_Product_Indexer_Price as PackageIndexer;

final class ObserverCacheIntegrationTest extends ConfigurableChildPriceTestCase
{
    public function testConfigChangeKeepsParentPrice(): void
    {
        $fixture = $this->createFixture(['parent_mode' => Helper::MODE_DEFAULT]);
        $parentId = (int) $fixture['parent_id'];
        $observer = new PackageObserver();

        $this->setGlobalEnabled(false);
        $observer->captureEnabledBeforeConfigSave($this->eventObserver());
        $this->setGlobalEnabled(true);
        $observer->cleanCatalogProductCacheAfterConfigChange($this->eventObserver());

        $parentAdmin = $this->loadProduct($parentId, 0);
        self::assertEqualsWithDelta(999.0, (float) $parentAdmin->getPrice(), 0.0001);
        self::assertEmpty($parentAdmin->getData('special_price'));
        $parentStore = $this->loadProduct($parentId);
        $parentStore->setCustomerGroupId(\Mage_Customer_Model_Group::NOT_LOGGED_IN_ID);
        self::assertEqualsWithDelta(10.0, (float) $parentStore->getFinalPrice(), 0.0001);

        $resource = Mage::getResourceSingleton('catalog/product_action');
        self::assertInstanceOf(ProductAction::class, $resource);
        $resource->updateAttributes([$parentId], ['price' => 777.0, 'special_price' => null], 0);
        $observer->captureEnabledBeforeConfigSave($this->eventObserver());
        $this->setGlobalEnabled(false);
        $observer->cleanCatalogProductCacheAfterConfigChange($this->eventObserver());

        $parentAdmin = $this->loadProduct($parentId, 0);
        self::assertEqualsWithDelta(777.0, (float) $parentAdmin->getPrice(), 0.0001);
    }

    public function testChildSaveClearsPriceCachesAndKeepsParentPrice(): void
    {
        $fixture = $this->createFixture(['parent_mode' => Helper::MODE_CHILD]);
        $parentId = (int) $fixture['parent_id'];
        $childId = (int) $fixture['child_a_id'];
        $parent = $this->loadProduct($parentId);
        $parent->setCustomerGroupId(\Mage_Customer_Model_Group::NOT_LOGGED_IN_ID);
        $priceModel = Mage::helper('configurablechildprice')->getConfigurablePriceModel($parent);
        $before = $priceModel->getChildPrices($parent);
        self::assertEqualsWithDelta(10.0, (float) $before[$childId]['final'], 0.0001);

        $child = $this->loadProduct($childId, 0);
        $child->setSpecialPrice(8.0)->setSpecialFromDate(null)->setSpecialToDate(null)->save();

        $after = $priceModel->getChildPrices($parent);
        self::assertEqualsWithDelta(8.0, (float) $after[$childId]['final'], 0.0001);
        $parentAdmin = $this->loadProduct($parentId, 0);
        self::assertEqualsWithDelta(999.0, (float) $parentAdmin->getPrice(), 0.0001);
        self::assertEmpty($parentAdmin->getData('special_price'));
    }

    public function testPriceIndexerDeclaresModeAttributeAndGlobalSettingDependencies(): void
    {
        $indexer = Mage::getModel('catalog/product_indexer_price');
        self::assertInstanceOf(PackageIndexer::class, $indexer);

        $attributes = new \ReflectionMethod($indexer, '_getDependentAttributes');
        $attributes->setAccessible(true);
        $dependentAttributes = $attributes->invoke($indexer);
        self::assertIsArray($dependentAttributes);
        self::assertContains(Helper::ATTRIBUTE_CODE, $dependentAttributes);

        $related = new \ReflectionProperty($indexer, '_relatedConfigSettings');
        $related->setAccessible(true);
        $settings = $related->getValue($indexer);
        self::assertIsArray($settings);
        self::assertContains(Helper::XML_PATH_ENABLED, $settings);
        self::assertContains(\Mage_Catalog_Helper_Data::XML_PATH_PRICE_SCOPE, $settings);
        self::assertContains(\Mage_CatalogInventory_Model_Stock_Item::XML_PATH_MANAGE_STOCK, $settings);
        self::assertContains(\Mage_Directory_Model_Currency::XML_PATH_CURRENCY_BASE, $settings);
        self::assertSame(array_values(array_unique($settings)), $settings);
    }

    private function eventObserver(): Observer
    {
        return new Observer(['event' => new Event([])]);
    }
}
