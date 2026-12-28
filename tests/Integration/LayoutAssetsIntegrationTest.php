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

        $handles = $this->layoutHandlesForProduct($parent, 'catalog_product_view');
        self::assertContains('configurablechildprice_product_view', $handles);
        self::assertNotContains('configurablechildprice_listing', $handles);

        $child = $this->loadProduct((int) $fixture['child_a_id']);
        $handles = $this->layoutHandlesForProduct($child, 'catalog_product_view');
        self::assertNotContains('configurablechildprice_product_view', $handles);
        self::assertNotContains('configurablechildprice_listing', $handles);

        $this->setGlobalEnabled(true);
        $resource = Mage::getResourceSingleton('catalog/product_action');
        $resource->updateAttributes([(int) $fixture['parent_id']], ['configurable_child_price_mode' => Helper::MODE_PARENT], 0);
        $parent = $this->loadProduct((int) $fixture['parent_id']);
        $handles = $this->layoutHandlesForProduct($parent, 'catalog_product_view');
        self::assertNotContains('configurablechildprice_product_view', $handles);
        self::assertNotContains('configurablechildprice_listing', $handles);
    }

    public function testCatalogListingAddsCssHandleOnlyWhenGlobalSettingIsEnabled(): void
    {
        $this->setGlobalEnabled(true);
        foreach (['catalog_category_view', 'catalogsearch_result_index', 'catalog_product_compare_index'] as $actionName) {
            $handles = $this->layoutHandlesForProduct(null, $actionName);
            self::assertContains('configurablechildprice_listing', $handles, $actionName);
            self::assertNotContains('configurablechildprice_product_view', $handles, $actionName);
        }
        $handles = $this->layoutHandlesForProduct(null, 'checkout_cart_index');
        self::assertNotContains('configurablechildprice_listing', $handles);
        self::assertNotContains('configurablechildprice_product_view', $handles);

        $this->setGlobalEnabled(false);
        $handles = $this->layoutHandlesForProduct(null, 'catalog_category_view');
        self::assertNotContains('configurablechildprice_listing', $handles);
        self::assertNotContains('configurablechildprice_product_view', $handles);
    }

    /**
     * @return list<string>
     */
    private function layoutHandlesForProduct(?\Mage_Catalog_Model_Product $product, string $fullActionName): array
    {
        if ($product !== null) {
            Mage::register('current_product', $product, true);
        } else {
            Mage::unregister('current_product');
        }
        try {
            $layout = new \Mage_Core_Model_Layout();
            $action = new class ($fullActionName) extends \Mage_Core_Controller_Varien_Action {
                public function __construct(private string $name) {}

                #[\Override]
                public function getFullActionName(string $delimiter = '_'): string
                {
                    return $this->name;
                }
            };
            $observer = new Observer([
                'event' => new Event(['layout' => $layout, 'action' => $action]),
            ]);
            (new PackageObserver())->addChildPriceLayoutHandle($observer);

            return $layout->getUpdate()?->getHandles() ?? [];
        } finally {
            Mage::unregister('current_product');
        }
    }
}
