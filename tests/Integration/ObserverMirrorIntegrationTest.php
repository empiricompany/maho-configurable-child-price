<?php

/**
 * Observer coverage: config changes, parent save, product deletion and indexer dependencies.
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

final class ObserverMirrorIntegrationTest extends ConfigurableChildPriceTestCase
{
    public function testConfigChangeSyncsMirrorOnlyWhenTurningChildModeOn(): void
    {
        $fixture = $this->createFixture(['parent_mode' => Helper::MODE_DEFAULT]);
        $parentId = (int) $fixture['parent_id'];
        $resource = Mage::getResourceSingleton('catalog/product_action');
        self::assertInstanceOf(ProductAction::class, $resource);
        $observer = new PackageObserver();

        $this->setGlobalEnabled(false);
        $observer->captureEnabledBeforeConfigSave($this->eventObserver());
        $this->setGlobalEnabled(true);
        $observer->cleanCatalogProductCacheAfterConfigChange($this->eventObserver());

        $parentAdmin = $this->loadProduct($parentId, 0);
        self::assertEqualsWithDelta(10.0, (float) $parentAdmin->getPrice(), 0.0001);

        $resource->updateAttributes([$parentId], ['price' => 777.0, 'special_price' => null], 0);
        $observer->captureEnabledBeforeConfigSave($this->eventObserver());
        $this->setGlobalEnabled(false);
        $observer->cleanCatalogProductCacheAfterConfigChange($this->eventObserver());

        $parentAdmin = $this->loadProduct($parentId, 0);
        self::assertEqualsWithDelta(777.0, (float) $parentAdmin->getPrice(), 0.0001);
    }

    public function testParentSaveAndChildDeletionRefreshMirroredParentPrice(): void
    {
        $fixture = $this->createFixture([
            'child_a_data' => ['special_price' => 8.0],
        ]);
        $parentId = (int) $fixture['parent_id'];

        $parent = $this->loadProduct($parentId, 0);
        $parent->setName('CCP parent renamed')->save();
        $parentAdmin = $this->loadProduct($parentId, 0);
        self::assertEqualsWithDelta(10.0, (float) $parentAdmin->getPrice(), 0.0001);
        self::assertEqualsWithDelta(8.0, (float) $parentAdmin->getData('special_price'), 0.0001);

        $this->loadProduct((int) $fixture['child_a_id'], 0)->delete();
        $parentAdmin = $this->loadProduct($parentId, 0);
        self::assertEqualsWithDelta(20.0, (float) $parentAdmin->getPrice(), 0.0001);
        self::assertEmpty($parentAdmin->getData('special_price'));

        $this->loadProduct((int) $fixture['child_b_id'], 0)->delete();
        $parentAdmin = $this->loadProduct($parentId, 0);
        self::assertEqualsWithDelta(0.0, (float) $parentAdmin->getPrice(), 0.0001);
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
    }

    private function eventObserver(): Observer
    {
        return new Observer(['event' => new Event([])]);
    }
}
