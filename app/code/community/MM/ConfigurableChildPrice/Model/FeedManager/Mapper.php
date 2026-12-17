<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

/**
 * @phpstan-type FeedChildPrice array{
 *     final: float,
 *     regular: float,
 *     special_price: ?float,
 *     special_from_date: ?string,
 *     special_to_date: ?string,
 * }
 */
class MM_ConfigurableChildPrice_Model_FeedManager_Mapper extends Maho_FeedManager_Model_Mapper
{
    /**
     * @var array<int, array<int, FeedChildPrice>>
     */
    private array $childVariantPriceData = [];

    /**
     * @return array<string, mixed>|null
     */
    #[\Override]
    protected function _getVariantPrices(Mage_Catalog_Model_Product $product): ?array
    {
        $parent = $this->getParentProduct($product);
        if ($parent === null || !$parent->isConfigurable()) {
            return null;
        }

        /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
        $helper = Mage::helper('configurablechildprice');
        if (!$helper->isChildPriceModeForProduct($parent)) {
            return parent::_getVariantPrices($product);
        }

        $childId = (int) $product->getId();
        $childData = $this->getChildVariantPriceData($parent)[$childId] ?? null;
        if ($childData === null) {
            $childData = $this->loadChildVariantPriceData($parent, $childId);
            if ($childData === null) {
                return parent::_getVariantPrices($product);
            }
        }

        $finalPrice = max(0.0, $this->applyParentCatalogRule($parent, $childData['final']));
        $regularPrice = max(0.0, $childData['regular']);
        $specialPrice = $childData['special_price'] === null ? null : max(0.0, $childData['special_price']);

        return [
            'final_price' => $finalPrice,
            'regular_price' => $regularPrice,
            'special_price' => $specialPrice,
            'price' => $finalPrice,
            'special_from_date' => $childData['special_from_date'],
            'special_to_date' => $childData['special_to_date'],
            'sale_price_effective_date' => Mage::helper('feedmanager/date')->toIso8601Range(
                $childData['special_from_date'],
                $childData['special_to_date'],
            ),
        ];
    }

    /**
     * @return array<int, FeedChildPrice>
     */
    private function getChildVariantPriceData(Mage_Catalog_Model_Product $parent): array
    {
        $parentId = (int) $parent->getId();
        if (isset($this->childVariantPriceData[$parentId])) {
            return $this->childVariantPriceData[$parentId];
        }

        /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
        $helper = Mage::helper('configurablechildprice');
        $priceModel = $helper->getConfigurablePriceModel($parent);
        $data = [];
        foreach ($priceModel->getChildren($parent) as $child) {
            $data[(int) $child->getId()] = $this->childPriceData($parent, $child, $priceModel);
        }

        return $this->childVariantPriceData[$parentId] = $data;
    }

    /**
     * @return FeedChildPrice|null
     */
    private function loadChildVariantPriceData(Mage_Catalog_Model_Product $parent, int $childId): ?array
    {
        if ($childId <= 0) {
            return null;
        }
        $child = Mage::getModel('catalog/product')
            ->setStoreId((int) $parent->getStoreId())
            ->load($childId);
        if (!$child->getId()) {
            return null;
        }

        /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
        $helper = Mage::helper('configurablechildprice');

        return $this->childPriceData($parent, $child, $helper->getConfigurablePriceModel($parent));
    }

    /**
     * @return FeedChildPrice
     */
    private function childPriceData(
        Mage_Catalog_Model_Product $parent,
        Mage_Catalog_Model_Product $child,
        MM_ConfigurableChildPrice_Model_Product_Type_Configurable_Price $priceModel,
    ): array {
        $priceModel->prepareChild($parent, $child);
        $child->setFinalPrice(null);
        $specialPrice = $child->getSpecialPrice();

        return [
            'final' => (float) $child->getFinalPrice(),
            'regular' => (float) ($child->getPrice() ?? 0.0),
            'special_price' => $specialPrice === null ? null : (float) $specialPrice,
            'special_from_date' => $child->getSpecialFromDate(),
            'special_to_date' => $child->getSpecialToDate(),
        ];
    }

    private function applyParentCatalogRule(Mage_Catalog_Model_Product $parent, float $childFinal): float
    {
        $pricedParent = clone $parent;
        $pricedParent->setFinalPrice($childFinal);
        Mage::dispatchEvent('catalog_product_get_final_price', [
            'product' => $pricedParent,
            'qty' => null,
        ]);
        $final = $pricedParent->getData('final_price');

        return $final === null ? $childFinal : (float) $final;
    }
}
