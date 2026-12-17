<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

class MM_ConfigurableChildPrice_Block_Catalog_Product_Price extends Mage_Catalog_Block_Product_Price
{
    #[\Override]
    protected function _toHtml(): string
    {
        $product = $this->getProduct();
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

        $template = (string) $this->getTemplate();
        if ($template === $this->getTierPriceTemplate()
            || $template === 'catalog/product/view/tierprices.phtml'
        ) {
            return '';
        }

        $originalProduct = $product;
        $priceModel = $helper->getConfigurablePriceModel($originalProduct);
        $from = $priceModel->getFromPrice($originalProduct);
        $clone = clone $originalProduct;
        if ($from !== null) {
            $clone->setData('price', (float) $from['regular']);
            $clone->setFinalPrice((float) $from['final']);
        } else {
            $clone->setData('price', 0.0);
            $clone->setFinalPrice(0.0);
            $clone->setData('minimal_price', null);
            $clone->setData('tier_price', []);
            $clone->setData('group_price', []);
        }
        $renderProduct = $clone;

        $this->setData('product', $renderProduct);
        try {
            $html = parent::_toHtml();
        } finally {
            $this->setData('product', $originalProduct);
        }

        if ($this->getDisplayMinimalPrice()
            && $html !== ''
            && !str_contains($html, 'minimal-price-link')
        ) {
            $label = '<span class="price-label configurablechildprice-from">'
                . $this->escapeHtml($this->__('From'))
                . '</span>';
            $pattern = '~<div\b[^>]*class="[^"]*price-box[^"]*"[^>]*>~';
            $html = preg_replace_callback(
                $pattern,
                static fn(array $matches): string => $matches[0] . $label,
                $html,
                1,
            ) ?? $html;
        }

        return $html;
    }
}
