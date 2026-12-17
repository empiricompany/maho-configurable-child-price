<?php

/**
 * The module installs cleanly on a fresh Maho store and exposes its classes and defaults.
 *
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 */

declare(strict_types=1);

namespace Empiricompany\ConfigurableChildPrice\Tests\Integration;

use Mage;

final class ModuleInstallationTest extends MahoTestCase
{
    public function testTheModuleIsActive(): void
    {
        self::assertTrue(Mage::getConfig()->getModuleConfig('MM_ConfigurableChildPrice')->is('active', 'true'));
    }

    public function testTheGlobalSettingIsOffByDefault(): void
    {
        self::assertSame('0', (string) Mage::getStoreConfig('catalog/configurablechildprice/enabled'));
    }

    public function testTheProductModeAttributeExists(): void
    {
        $attribute = Mage::getSingleton('eav/config')->getAttribute('catalog_product', 'configurable_child_price_mode');
        self::assertNotNull($attribute);
        self::assertTrue((bool) $attribute->getId());
        self::assertContains('configurable', array_map('strval', (array) $attribute->getApplyTo()));
    }

    public function testTheModuleClassesAreAutoloadable(): void
    {
        $classes = [
            \MM_ConfigurableChildPrice_Helper_Data::class,
            \MM_ConfigurableChildPrice_Helper_ConfigurableSwatches_ListPrice::class,
            \MM_ConfigurableChildPrice_Model_Observer::class,
            \MM_ConfigurableChildPrice_Model_Product_Indexer_Price::class,
            \MM_ConfigurableChildPrice_Model_Product_Type_Configurable_Price::class,
            \MM_ConfigurableChildPrice_Model_Resource_Product_Indexer_Price_Configurable::class,
            \MM_ConfigurableChildPrice_Model_CatalogInventory_Stock_Item::class,
            \MM_ConfigurableChildPrice_Block_Catalog_Product_Price::class,
            \MM_ConfigurableChildPrice_Block_CatalogInventory_Qtyincrements::class,
            \MM_ConfigurableChildPrice_Block_Checkout_Cart_Item_Renderer_Configurable::class,
            \MM_ConfigurableChildPrice_Block_Product_View_Type_Configurable::class,
            \MM_ConfigurableChildPrice_Block_StructuredData_Jsonld_Product::class,
        ];

        foreach ($classes as $class) {
            self::assertTrue(class_exists($class), $class);
        }
    }
}
