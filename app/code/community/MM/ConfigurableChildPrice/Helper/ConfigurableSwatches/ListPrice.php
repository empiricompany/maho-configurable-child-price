<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

class MM_ConfigurableChildPrice_Helper_ConfigurableSwatches_ListPrice extends Mage_ConfigurableSwatches_Helper_List_Price
{
    /**
     * @param array<int, Mage_Catalog_Model_Product> $products
     */
    #[\Override]
    public function attachConfigurableProductChildrenPricesMapping(array $products, ?int $storeId = null): void
    {
        /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
        $helper = Mage::helper('configurablechildprice');
        $regularProducts = [];

        foreach ($products as $product) {
            if (!$product instanceof Mage_Catalog_Model_Product) {
                continue;
            }
            if ($product->getTypeId() === Mage_Catalog_Model_Product_Type::TYPE_CONFIGURABLE
                && $helper->isChildPriceModeForProduct($product, $storeId)
            ) {
                $this->attachChildPriceMapping($product, $storeId);
            } else {
                $regularProducts[] = $product;
            }
        }

        if ($regularProducts !== []) {
            parent::attachConfigurableProductChildrenPricesMapping($regularProducts, $storeId);
        }
    }

    protected function attachChildPriceMapping(
        Mage_Catalog_Model_Product $product,
        ?int $storeId,
    ): void {
        $listSwatchAttrId = (int) ($product->getListSwatchAttrId() ?? 0);
        $result = [];

        /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
        $helper = Mage::helper('configurablechildprice');
        $priceModel = $helper->getConfigurablePriceModel($product);
        $from = $priceModel->getFromPrice($product);
        $variantMap = $priceModel->getVariantPriceMap($product);

        /** @var Mage_Catalog_Helper_Product_Type_Composite $compositeHelper */
        $compositeHelper = Mage::helper('catalog/product_type_composite');
        $fromFinal = $from !== null ? $compositeHelper->convertPrice($from['final'], true, $storeId) : 0.0;
        $fromRegular = $from !== null ? $compositeHelper->convertPrice($from['regular'], true, $storeId) : 0.0;

        /** @var Mage_Catalog_Model_Product_Type_Configurable $typeInstance */
        $typeInstance = $product->getTypeInstance();
        $allowedAttributes = $typeInstance->getConfigurableAttributeCollection($product);
        foreach ($allowedAttributes as $attribute) {
            if (!$attribute instanceof Mage_Catalog_Model_Product_Type_Configurable_Attribute) {
                continue;
            }
            if ((int) $attribute->getAttributeId() !== $listSwatchAttrId) {
                continue;
            }
            $productAttribute = $attribute->getProductAttribute();
            $attributeCode = $productAttribute ? $productAttribute->getAttributeCode() : null;
            if ($attributeCode === null || $attributeCode === '') {
                continue;
            }

            foreach ($attribute->getPrices() ?: [] as $attributePrice) {
                if (!isset($attributePrice['value_index'])) {
                    continue;
                }
                $valueIndex = (string) $attributePrice['value_index'];
                $label = (string) ($attributePrice['store_label'] ?? $attributePrice['label'] ?? '');
                if ($label === '') {
                    continue;
                }

                $best = null;
                $bestId = 0;
                foreach ($variantMap as $childId => $variant) {
                    $childValue = $variant['attributes'][$attributeCode] ?? null;
                    if ($childValue === null || (string) $childValue !== $valueIndex) {
                        continue;
                    }
                    $price = [
                        'final' => $variant['final'],
                        'regular' => $variant['regular'],
                    ];
                    if ($best === null) {
                        $best = $price;
                        $bestId = (int) $childId;
                        continue;
                    }
                    $compare = round($price['final'], 4) <=> round($best['final'], 4);
                    if ($compare === 0) {
                        $compare = round($price['regular'], 4) <=> round($best['regular'], 4);
                    }
                    if ($compare === 0) {
                        $compare = (int) $childId <=> $bestId;
                    }
                    if ($compare < 0) {
                        $best = $price;
                        $bestId = (int) $childId;
                    }
                }

                $final = $best !== null
                    ? $compositeHelper->convertPrice($best['final'], true, $storeId)
                    : $fromFinal;
                $regular = $best !== null
                    ? $compositeHelper->convertPrice($best['regular'], true, $storeId)
                    : $fromRegular;
                $result[Mage_ConfigurableSwatches_Helper_Data::normalizeKey($label)] = [
                    'price' => round($final - $fromFinal, 4),
                    'oldPrice' => round($regular - $fromRegular, 4),
                ];
            }
        }

        $product->setSwatchPrices($result);
    }
}
