<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

class MM_ConfigurableChildPrice_Block_CatalogInventory_Qtyincrements extends Mage_CatalogInventory_Block_Qtyincrements
{
    #[\Override]
    protected function _toHtml(): string
    {
        $product = $this->_getProduct();
        if (!$product instanceof Mage_Catalog_Model_Product
            || $product->getTypeId() !== Mage_Catalog_Model_Product_Type::TYPE_CONFIGURABLE
        ) {
            return parent::_toHtml();
        }
        /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
        $helper = Mage::helper('configurablechildprice');
        if (!$helper->isChildPriceModeForProduct($product)) {
            return parent::_toHtml();
        }
        $html = parent::_toHtml();
        if ($html === '') {
            return '';
        }
        return preg_replace(
            '/class="product-pricing"/',
            'class="product-pricing configurablechildprice-qty-increments"',
            $html,
            1,
        ) ?? $html;
    }
}
