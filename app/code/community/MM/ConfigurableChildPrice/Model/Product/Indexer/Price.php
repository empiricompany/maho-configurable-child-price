<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

class MM_ConfigurableChildPrice_Model_Product_Indexer_Price extends Mage_Catalog_Model_Product_Indexer_Price
{
    #[\Override]
    protected function _construct(): void
    {
        parent::_construct();
        if (!in_array(MM_ConfigurableChildPrice_Helper_Data::XML_PATH_ENABLED, $this->_relatedConfigSettings, true)) {
            $this->_relatedConfigSettings[] = MM_ConfigurableChildPrice_Helper_Data::XML_PATH_ENABLED;
        }
    }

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
