<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

class MM_ConfigurableChildPrice_Block_Checkout_Cart_Item_Renderer_Configurable extends Mage_Checkout_Block_Cart_Item_Renderer_Configurable
{
    #[\Override]
    public function getProductThumbnail(): \Mage_Catalog_Helper_Image
    {
        $product = $this->getProduct();
        if ($this->getItem() !== null
            && $product instanceof Mage_Catalog_Model_Product
            && $product->getTypeId() === Mage_Catalog_Model_Product_Type::TYPE_CONFIGURABLE
        ) {
            /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
            $helper = Mage::helper('configurablechildprice');
            if ($helper->isChildPriceModeForProduct($product)) {
                $child = $this->getChildProduct();
                if ($child instanceof Mage_Catalog_Model_Product
                    && $child->getImage()
                    && $child->getImage() !== 'no_selection'
                ) {
                    /** @var Mage_Catalog_Helper_Image $imageHelper */
                    $imageHelper = $this->helper('catalog/image');
                    return $imageHelper->init($child, 'image');
                }
            }
        }

        return parent::getProductThumbnail();
    }
}
