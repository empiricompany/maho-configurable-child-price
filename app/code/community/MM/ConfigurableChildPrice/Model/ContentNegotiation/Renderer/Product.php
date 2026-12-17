<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

class MM_ConfigurableChildPrice_Model_ContentNegotiation_Renderer_Product extends Maho_ContentNegotiation_Model_Renderer_Product
{
    #[\Override]
    public function render(): ?string
    {
        $markdown = parent::render();
        if ($markdown === null) {
            return null;
        }

        $product = Mage::registry('current_product');
        if (!$product instanceof Mage_Catalog_Model_Product
            || !$product->getId()
            || $product->getTypeId() !== Mage_Catalog_Model_Product_Type::TYPE_CONFIGURABLE
        ) {
            return $markdown;
        }

        /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
        $helper = Mage::helper('configurablechildprice');
        if (!$helper->isChildPriceModeForProduct($product)) {
            return $markdown;
        }

        $pricesByCell = $this->getChildFormattedPricesByCell($product);
        if ($pricesByCell === []) {
            return $markdown;
        }

        return $this->replaceOptionsTablePrices($markdown, $pricesByCell);
    }

    /**
     * @return array<string, string>
     */
    private function getChildFormattedPricesByCell(Mage_Catalog_Model_Product $product): array
    {
        /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
        $helper = Mage::helper('configurablechildprice');
        $priceModel = $helper->getConfigurablePriceModel($product);
        $prices = [];
        foreach ($priceModel->getChildren($product) as $child) {
            $priceModel->prepareChild($product, $child);
            $child->setFinalPrice(null);
            $finalPrice = $this->applyParentCatalogRule($product, (float) $child->getFinalPrice());
            $sku = (string) $child->getSku();
            if ($sku === '') {
                continue;
            }
            $prices[$this->cell($sku)] = $this->formatPrice(
                $this->displayPrice($product, max(0.0, $finalPrice)),
            );
        }

        return $prices;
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

    /**
     * @param array<string, string> $pricesByCell
     */
    private function replaceOptionsTablePrices(string $markdown, array $pricesByCell): string
    {
        $optionsHeading = '## ' . $this->__('Options');
        $lines = explode("\n", $markdown);
        $inOptions = false;
        $skuIndex = null;
        $priceIndex = null;
        $priceHeader = $this->__('Price');

        foreach ($lines as $index => $line) {
            if ($line === $optionsHeading) {
                $inOptions = true;
                continue;
            }
            if (!$inOptions) {
                continue;
            }
            if (str_starts_with($line, '## ')) {
                break;
            }

            $trimmed = trim($line);
            if (!str_starts_with($trimmed, '|')) {
                $skuIndex = null;
                $priceIndex = null;
                continue;
            }

            $cells = $this->splitTableRow($trimmed);
            if ($cells === []) {
                continue;
            }
            if ($skuIndex === null || $priceIndex === null) {
                $foundSku = array_search('SKU', $cells, true);
                $foundPrice = array_search($priceHeader, $cells, true);
                if ($foundSku !== false && $foundPrice !== false) {
                    $skuIndex = (int) $foundSku;
                    $priceIndex = (int) $foundPrice;
                }
                continue;
            }
            if (isset($cells[$skuIndex], $cells[$priceIndex], $pricesByCell[$cells[$skuIndex]])) {
                $cells[$priceIndex] = $pricesByCell[$cells[$skuIndex]];
                $lines[$index] = '| ' . implode(' | ', $cells) . ' |';
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @return list<string>
     */
    private function splitTableRow(string $line): array
    {
        $line = substr($line, 1);
        if (str_ends_with($line, '|')) {
            $line = substr($line, 0, -1);
        }
        $cells = preg_split('/(?<!\\\\)\\|/', $line);
        if (!is_array($cells)) {
            return [];
        }

        return array_map(trim(...), $cells);
    }
}
