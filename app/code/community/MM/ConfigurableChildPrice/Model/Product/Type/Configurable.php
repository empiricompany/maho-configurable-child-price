<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

class MM_ConfigurableChildPrice_Model_Product_Type_Configurable extends Mage_Catalog_Model_Product_Type_Configurable
{
    /**
     * Keep the typed contract while the backend duplicate saves the new product before it gives it a SKU.
     */
    #[\Override]
    public function getSku(?Mage_Catalog_Model_Product $product = null): string
    {
        $resolved = $this->getProduct($product);
        if (!$resolved instanceof Mage_Catalog_Model_Product) {
            return '';
        }
        return (string) parent::getSku($product);
    }
}
