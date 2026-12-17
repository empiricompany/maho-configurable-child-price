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

        $variants = [];
        foreach ($this->getChildVariantProducts($product, $attributeCodes) as $child) {
            $childId = (int) $child->getId();
            if (!isset($variantPrices[$childId])) {
                continue;
            }
            $childValidUntil = $this->_getPriceValidUntil($child);
            $priceValidUntil = $childValidUntil !== '' ? $childValidUntil : $fallbackValidUntil;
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

        $children = [];
        foreach ($priceModel->getChildren($product) as $child) {
            $children[(int) $child->getId()] = $child;
        }

        $prices = [];
        foreach ($variantPrices as $childId => $variantPrice) {
            if (!isset($children[$childId])) {
                continue;
            }
            $childPrice = (float) $variantPrice['final'];
            if ($childPrice > 0) {
                $prices[] = $structuredHelper->getDisplayPrice($children[$childId], $childPrice);
            }
        }
        return $prices;
    }

    /**
     * Enabled child products with the attributes the variant nodes and the child special date need.
     *
     * @param array<int, string> $attributeCodes
     * @return array<int, Mage_Catalog_Model_Product>
     */
    private function getChildVariantProducts(
        Mage_Catalog_Model_Product $product,
        array $attributeCodes,
    ): array {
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
