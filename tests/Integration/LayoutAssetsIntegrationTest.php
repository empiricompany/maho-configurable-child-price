<?php

/**
 * Conditional layout handles for storefront assets.
 *
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 */

declare(strict_types=1);

namespace Empiricompany\ConfigurableChildPrice\Tests\Integration;

use Mage;
use Maho\Event;
use Maho\Event\Observer;
use MM_ConfigurableChildPrice_Helper_Data as Helper;
use MM_ConfigurableChildPrice_Model_Observer as PackageObserver;

final class LayoutAssetsIntegrationTest extends ConfigurableChildPriceTestCase
{
    public function testProductViewAddsAssetsOnlyForChildModeConfigurableProduct(): void
    {
        $fixture = $this->createFixture(['parent_mode' => Helper::MODE_CHILD]);
        $parent = $this->loadProduct((int) $fixture['parent_id']);

        $handles = $this->layoutHandlesForProduct($parent);
        self::assertContains('configurablechildprice_product_view', $handles);

        $child = $this->loadProduct((int) $fixture['child_a_id']);
        $handles = $this->layoutHandlesForProduct($child);
        self::assertNotContains('configurablechildprice_product_view', $handles);

        $this->setGlobalEnabled(true);
        $resource = Mage::getResourceSingleton('catalog/product_action');
        $resource->updateAttributes([(int) $fixture['parent_id']], ['configurable_child_price_mode' => Helper::MODE_PARENT], 0);
        $parent = $this->loadProduct((int) $fixture['parent_id']);
        $handles = $this->layoutHandlesForProduct($parent);
        self::assertNotContains('configurablechildprice_product_view', $handles);
    }

    /**
     * @return list<string>
     */
    private function layoutHandlesForProduct(\Mage_Catalog_Model_Product $product): array
    {
        Mage::register('current_product', $product, true);
        try {
            $layout = new \Mage_Core_Model_Layout();
            $observer = new Observer([
                'event' => new Event(['layout' => $layout]),
            ]);
            (new PackageObserver())->addChildPriceLayoutHandle($observer);

            return $layout->getUpdate()?->getHandles() ?? [];
        } finally {
            Mage::unregister('current_product');
        }
    }
}
