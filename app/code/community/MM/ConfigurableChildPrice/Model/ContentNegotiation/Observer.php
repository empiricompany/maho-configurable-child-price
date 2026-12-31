<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

class MM_ConfigurableChildPrice_Model_ContentNegotiation_Observer
{
    /**
     * Content Negotiation builds the product summary from the product model. In child price mode the
     * core renderer would combine the child final price with the parent regular price, so on markdown
     * requests set the same final and crossed-out data that the storefront uses.
     */
    #[Maho\Config\Observer('catalog_controller_product_init_after')]
    public function prepareMarkdownProductPrices(Maho\Event\Observer $observer): void
    {
        try {
            $product = $observer->getEvent()?->getData('product');
            if (!$product instanceof Mage_Catalog_Model_Product
                || $product->getTypeId() !== Mage_Catalog_Model_Product_Type::TYPE_CONFIGURABLE
            ) {
                return;
            }
            if (!Mage::helper('core')->isModuleEnabled('Maho_ContentNegotiation')
                || !class_exists('Maho_ContentNegotiation_Helper_Data')
            ) {
                return;
            }
            $request = Mage::app()->getRequest();
            if (!$request instanceof Mage_Core_Controller_Request_Http) {
                return;
            }
            $contentHelper = Mage::helper('contentnegotiation');
            if (!$contentHelper instanceof Maho_ContentNegotiation_Helper_Data
                || $contentHelper->markdownRoute($request) === null
            ) {
                return;
            }

            /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
            $helper = Mage::helper('configurablechildprice');
            if (!$helper->isChildPriceModeForProduct($product)) {
                return;
            }
            $priceModel = $helper->getConfigurablePriceModel($product);
            $from = $priceModel->getFromPrice($product);
            if ($from === null) {
                return;
            }
            $final = (float) $from['final'];
            $display = $priceModel->getCrossedOutDisplayData(
                $product,
                (int) $product->getId(),
                $final,
                (float) $from['regular'],
            );
            $product->setData('final_price', $final);
            $product->setData('crossed_out_price', $display['price']);
            $product->setData('crossed_out_final_price', $final);
            $product->setData('crossed_out_price_period_days', $display['period_days']);
        } catch (\Throwable $e) {
            Mage::logException($e);
        }
    }

    #[Maho\Config\Observer('contentnegotiation_product_variants_build')]
    public function applyChildVariantPrices(Maho\Event\Observer $observer): void
    {
        try {
            $event = $observer->getEvent();
            if ($event === null) {
                return;
            }
            $product = $event->getProduct();
            if (!$product instanceof Mage_Catalog_Model_Product
                || $product->getTypeId() !== Mage_Catalog_Model_Product_Type::TYPE_CONFIGURABLE
            ) {
                return;
            }

            /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
            $helper = Mage::helper('configurablechildprice');
            if (!$helper->isChildPriceModeForProduct($product)) {
                return;
            }

            $transport = $event->getVariants();
            if (!$transport instanceof Maho\DataObject) {
                return;
            }
            $variants = $transport->getData('variants');
            if (!is_array($variants)) {
                return;
            }

            $variantPrices = $helper->getConfigurablePriceModel($product)->getVariantPriceMap($product);
            if ($variantPrices === []) {
                return;
            }

            foreach ($variants as $index => $variant) {
                if (!is_array($variant)) {
                    continue;
                }
                $child = $variant['child'] ?? null;
                if (!$child instanceof Mage_Catalog_Model_Product) {
                    continue;
                }
                $childId = (int) $child->getId();
                if ($childId <= 0 || !isset($variantPrices[$childId])) {
                    continue;
                }
                $variants[$index]['price'] = max(0.0, (float) $variantPrices[$childId]['final']);
            }

            $transport->setData('variants', $variants);
        } catch (\Throwable $e) {
            Mage::logException($e);
        }
    }
}
