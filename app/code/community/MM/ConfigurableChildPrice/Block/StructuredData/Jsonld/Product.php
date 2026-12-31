<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

class MM_ConfigurableChildPrice_Block_StructuredData_Jsonld_Product extends Maho_StructuredData_Block_Jsonld_Product
{
    /**
     * @return array<string, mixed>
     */
    #[\Override]
    protected function _getProductGroupData(Mage_Catalog_Model_Product $product): array
    {
        /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
        $helper = Mage::helper('configurablechildprice');
        if (!$helper->isChildPriceModeForProduct($product)) {
            return parent::_getProductGroupData($product);
        }

        $structuredHelper = Mage::helper('structureddata');

        $attributeCodes = [];
        /** @var Mage_Catalog_Model_Product_Type_Configurable $typeInstance */
        $typeInstance = $product->getTypeInstance(true);
        $attributesInfo = $typeInstance->getConfigurableAttributesAsArray($product);
        foreach ($attributesInfo as $attribute) {
            $attributeCodes[] = (string) $attribute['attribute_code'];
        }

        $currency = $structuredHelper->getCurrencyCode($product->getStoreId());
        $priceModel = $helper->getConfigurablePriceModel($product);
        $variantPrices = $priceModel->getVariantPriceMap($product);

        $sharedOffer = $this->_getSharedOfferFields($product, $currency);
        $fallbackValidUntil = $structuredHelper->getFallbackPriceValidUntil($product->getStoreId());

        $hidesPrice = Mage::helper('catalog')->canApplyMsrp($product);

        $variants = [];
        foreach ($this->_getVariantProducts($product, $attributeCodes) as $child) {
            $childId = (int) $child->getId();
            if (!isset($variantPrices[$childId])) {
                continue;
            }
            $variantPrice = $variantPrices[$childId];
            $parentRule = $priceModel->applyParentCatalogRule($product, (float) $variantPrice['regular']);
            $priceValidUntil = $this->getVariantPriceValidUntil(
                $child,
                (float) $variantPrice['final'],
                (float) $variantPrice['raw_final'],
                $parentRule,
                $fallbackValidUntil,
            );
            $variant = $this->_getVariantData(
                $child,
                $product,
                $attributeCodes,
                $sharedOffer,
                (float) $variantPrices[$childId]['final'],
                $currency,
                $priceValidUntil,
            );
            if ($variant !== []) {
                if ($hidesPrice) {
                    unset($variant['offers']);
                }
                $variants[] = $variant;
                if (count($variants) >= self::VARIANTS_LIMIT) {
                    break;
                }
            }
        }
        if ($variants === []) {
            return [];
        }

        $data = $this->_getCommonData($product, 'ProductGroup');
        $this->_addIdentifierData($data, $product);

        $sku = (string) $product->getSku();
        if ($sku !== '') {
            $data['productGroupID'] = $sku;
        }

        $data['variesBy'] = array_map(
            static fn(string $code): string => in_array($code, self::VARIANT_PROPERTIES, true)
                ? Maho_StructuredData_Helper_Data::SCHEMA . $code
                : $code,
            $attributeCodes,
        );
        $data['hasVariant'] = $variants;

        $this->_addReviewData($data, $product);

        return $data;
    }

    /**
     * @return array<int, float>
     */
    #[\Override]
    protected function _collectPrices(Mage_Catalog_Model_Product $product): array
    {
        if ($product->getTypeId() !== Mage_Catalog_Model_Product_Type::TYPE_CONFIGURABLE) {
            return parent::_collectPrices($product);
        }

        /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
        $helper = Mage::helper('configurablechildprice');
        if (!$helper->isChildPriceModeForProduct($product)) {
            return parent::_collectPrices($product);
        }

        $structuredHelper = Mage::helper('structureddata');
        $priceModel = $helper->getConfigurablePriceModel($product);
        $variantPrices = $priceModel->getVariantPriceMap($product);
        if ($variantPrices === []) {
            return [];
        }

        $prices = [];
        foreach ($variantPrices as $variantPrice) {
            $childPrice = (float) $variantPrice['final'];
            if ($childPrice > 0) {
                $prices[] = $structuredHelper->getDisplayPrice($product, $childPrice);
            }
        }
        return $prices;
    }

    /**
     * @param array<int, string> $attributeCodes
     * @param array<string, mixed> $sharedOffer
     * @return array<string, mixed>
     */
    #[\Override]
    protected function _getVariantData(
        Mage_Catalog_Model_Product $child,
        Mage_Catalog_Model_Product $parent,
        array $attributeCodes,
        array $sharedOffer,
        float $price,
        string $currency,
        string $priceValidUntil,
    ): array {
        $variant = parent::_getVariantData($child, $parent, $attributeCodes, $sharedOffer, $price, $currency, $priceValidUntil);
        if ($variant === []) {
            return [];
        }

        /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
        $helper = Mage::helper('configurablechildprice');
        if ($helper->isChildPriceModeForProduct($parent)) {
            /** @var Maho_StructuredData_Helper_Data $structuredHelper */
            $structuredHelper = Mage::helper('structureddata');
            $variant['offers']['price'] = $structuredHelper->formatPrice(
                $structuredHelper->getDisplayPrice($parent, $price),
            );
        }

        return $variant;
    }

    /**
     * Validity of the advertised variant price, using the parent catalog rule end date when it wins.
     *
     * @param array{price: float, end_date: ?string} $parentRule
     */
    private function getVariantPriceValidUntil(
        Mage_Catalog_Model_Product $child,
        float $effectiveFinal,
        float $rawFinal,
        array $parentRule,
        string $fallbackValidUntil,
    ): string {
        if (round($rawFinal, 4) > round($effectiveFinal, 4)
            && abs(round($effectiveFinal, 4) - round($parentRule['price'], 4)) < 0.0001
        ) {
            return $parentRule['end_date'] ?? $fallbackValidUntil;
        }

        $childValidUntil = $this->_getPriceValidUntil($child);
        return $childValidUntil !== '' ? $childValidUntil : $fallbackValidUntil;
    }

    /**
     * Enabled child products with the attributes the variant nodes and the child special date need.
     *
     * @param array<int, string> $attributeCodes
     * @return array<int, Mage_Catalog_Model_Product>
     */
    #[\Override]
    protected function _getVariantProducts(
        Mage_Catalog_Model_Product $product,
        array $attributeCodes,
    ): array {
        /** @var MM_ConfigurableChildPrice_Helper_Data $childPriceHelper */
        $childPriceHelper = Mage::helper('configurablechildprice');
        if (!$childPriceHelper->isChildPriceModeForProduct($product)) {
            return parent::_getVariantProducts($product, $attributeCodes);
        }

        $helper = Mage::helper('structureddata');
        $store = $product->getStoreId();

        $attributes = array_unique(array_merge(
            [
                'name', 'price', 'special_price', 'special_from_date', 'special_to_date',
                'tax_class_id', 'image', 'url_key', 'visibility', 'weight',
            ],
            array_filter([
                $helper->getGtinAttribute($store),
                $helper->getMpnAttribute($store),
                $helper->getConditionAttribute($store),
            ], boolval(...)),
            $attributeCodes,
        ));

        /** @var Mage_Catalog_Model_Product_Type_Configurable $typeInstance */
        $typeInstance = $product->getTypeInstance(true);
        $typeInstance->setStoreFilter($product->getStore(), $product);
        $collection = $typeInstance->getUsedProductCollection($product)
            ->addAttributeToSelect($attributes)
            ->addAttributeToFilter('status', Mage_Catalog_Model_Product_Status::STATUS_ENABLED)
            ->addFilterByRequiredOptions()
            ->setPageSize(self::VARIANTS_LIMIT);

        return array_values(iterator_to_array($collection));
    }
}
