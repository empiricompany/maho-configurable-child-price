<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

class MM_ConfigurableChildPrice_Model_ContentNegotiation_Observer
{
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
                $finalPrice = $this->applyParentCatalogRule($product, (float) $variantPrices[$childId]['final']);
                $variants[$index]['price'] = max(0.0, $finalPrice);
            }

            $transport->setData('variants', $variants);
        } catch (\Throwable $e) {
            Mage::logException($e);
        }
    }

    private function applyParentCatalogRule(Mage_Catalog_Model_Product $product, float $childFinal): float
    {
        $pricedProduct = clone $product;
        $pricedProduct->setFinalPrice($childFinal);
        Mage::dispatchEvent('catalog_product_get_final_price', [
            'product' => $pricedProduct,
            'qty' => null,
        ]);
        $final = $pricedProduct->getData('final_price');

        return $final === null ? $childFinal : (float) $final;
    }
}
