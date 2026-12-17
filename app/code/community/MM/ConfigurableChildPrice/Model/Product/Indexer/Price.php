<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

class MM_ConfigurableChildPrice_Model_Product_Indexer_Price extends Mage_Catalog_Model_Product_Indexer_Price
{
    /**
     * @var list<string>
     */
    #[\Override]
    protected array $_relatedConfigSettings = [
        Mage_Catalog_Helper_Data::XML_PATH_PRICE_SCOPE,
        Mage_CatalogInventory_Model_Stock_Item::XML_PATH_MANAGE_STOCK,
        Mage_Directory_Model_Currency::XML_PATH_CURRENCY_BASE,
        MM_ConfigurableChildPrice_Helper_Data::XML_PATH_ENABLED,
    ];

    /**
     * @return list<string>
     */
    #[\Override]
    protected function _getDependentAttributes(): array
    {
        return array_values(array_unique(array_merge(
            parent::_getDependentAttributes(),
            [MM_ConfigurableChildPrice_Helper_Data::ATTRIBUTE_CODE],
        )));
    }
}
