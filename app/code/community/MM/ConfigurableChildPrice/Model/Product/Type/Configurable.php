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
        $product = $this->getProduct($product);
        if (!$product instanceof Mage_Catalog_Model_Product) {
            return '';
        }
        $simpleOption = $product->getCustomOption('simple_product');
        if ($simpleOption) {
            $optionProduct = $simpleOption->getProduct();
            $simpleSku = $optionProduct ? $optionProduct->getSku() : null;
            $sku = $this->getOptionSku($product, $simpleSku);
        } else {
            $rawSku = $product->getData('sku');
            $sku = is_scalar($rawSku) ? (string) $rawSku : null;
            if ($product->getCustomOption('option_ids')) {
                $sku = $this->getOptionSku($product, $sku);
            }
        }
        return (string) $sku;
    }
}
