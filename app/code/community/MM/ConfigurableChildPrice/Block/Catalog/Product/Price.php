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
        $layout = $this->getLayout();
        $viewBlock = $layout ? $layout->getBlock('product.info') : null;
        $tierPriceTemplate = $viewBlock instanceof Mage_Catalog_Block_Product_Abstract
            ? $viewBlock->getTierPriceTemplate()
            : 'catalog/product/view/tierprices.phtml';
        if ($template === $tierPriceTemplate
            || $template === $this->getTierPriceTemplate()
            || $template === 'catalog/product/view/tierprices.phtml'
        ) {
            return '';
        }

        $originalProduct = $product;
        $priceModel = $helper->getConfigurablePriceModel($originalProduct);
        $selectedChild = $priceModel->getSelectedChild($originalProduct);
        $isFromPrice = $selectedChild === null;
        $clone = clone $originalProduct;
        if ($selectedChild !== null) {
            $selectedChildId = (int) $selectedChild->getId();
            $childPrices = $priceModel->getChildPrices($originalProduct);
            $regularPrice = isset($childPrices[$selectedChildId])
                ? (float) $childPrices[$selectedChildId]['regular']
                : (float) $selectedChild->getPrice();
            $priceProduct = clone $originalProduct;
            $priceProduct->setFinalPrice(null);
            $priceProduct->setData('calculated_final_price', null);
            $configuredFinalPrice = (float) $priceProduct->getFinalPrice();
            $clone->setData('price', $regularPrice);
            $clone->setFinalPrice($configuredFinalPrice);
            $clone->setData('minimal_price', null);
            $clone->setData('tier_price', []);
            $clone->setData('group_price', []);
        } else {
            $hasIndexData = $this->getDisplayMinimalPrice()
                && $originalProduct->getData('min_price') !== null
                && $originalProduct->getData('max_price') !== null;
            $indexPrice = $hasIndexData ? $originalProduct->getData('price') : null;
            $indexFinal = $hasIndexData ? $originalProduct->getData('final_price') : null;
            if (is_numeric($indexPrice) && is_numeric($indexFinal)) {
                $clone->setData('price', (float) $indexPrice);
                $clone->setFinalPrice((float) $indexFinal);
            } else {
                $from = $priceModel->getFromPrice($originalProduct);
                if ($from !== null) {
                    $clone->setData('price', (float) $from['regular']);
                    $clone->setFinalPrice((float) $from['final']);
                } else {
                    $clone->setData('price', 0.0);
                    $clone->setFinalPrice(0.0);
                }
            }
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

        if ($isFromPrice
            && $this->getDisplayMinimalPrice()
            && $html !== ''
            && !str_contains($html, 'minimal-price-link')
        ) {
            $label = '<span class="price-label configurablechildprice-from">'
                . $this->escapeHtml($this->__('From'))
                . '</span>';
            $html = '<div class="configurablechildprice-price">' . $label . $html . '</div>';
        }

        return $html;
    }
}
