<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

/** @var Mage_Core_Model_Resource_Setup $this */
$this->startSetup();

$eavSetup = new Mage_Catalog_Model_Resource_Setup('catalog_setup');
$eavSetup->addAttribute(Mage_Catalog_Model_Product::ENTITY, MM_ConfigurableChildPrice_Helper_Data::ATTRIBUTE_CODE, [
    'type' => 'int',
    'label' => 'Configurable Child Price Mode',
    'note' => 'Changing this value requires reindexing Product Prices.',
    'input' => 'select',
    'source' => 'configurablechildprice/source_mode',
    'required' => false,
    'sort_order' => 100,
    'global' => Mage_Catalog_Model_Resource_Eav_Attribute::SCOPE_GLOBAL,
    'visible' => true,
    'searchable' => false,
    'filterable' => false,
    'comparable' => false,
    'visible_on_front' => false,
    'used_in_product_listing' => true,
    'unique' => false,
    'user_defined' => false,
    'default' => (string) MM_ConfigurableChildPrice_Helper_Data::MODE_DEFAULT,
    'is_configurable' => false,
    'apply_to' => Mage_Catalog_Model_Product_Type::TYPE_CONFIGURABLE,
    'group' => 'Prices',
]);

$this->endSetup();
