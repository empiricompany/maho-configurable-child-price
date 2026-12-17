<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

/**
 * @phpstan-type ChildPrice array{final: float, regular: float}
 * @phpstan-type VariantPrice array{final: float, regular: float, attributes: array<string, int|string>}
 */
class MM_ConfigurableChildPrice_Model_Product_Type_Configurable_Price extends Mage_Catalog_Model_Product_Type_Configurable_Price
{
    /**
     * Reentrancy guard for parent products currently being priced from their children.
     *
     * @var array<int, true>
     */
    private static array $processingParentIds = [];

    #[\Override]
    public function getFinalPrice(?float $qty, Mage_Catalog_Model_Product $product): float
    {
        if (!$this->isChildPriceMode($product->getStoreId(), $product)) {
            return parent::getFinalPrice($qty, $product);
        }

        if (is_null($qty) && !is_null($product->getCalculatedFinalPrice())) {
            return $product->getCalculatedFinalPrice();
        }

        $child = $this->getSelectedChild($product);
        if ($child !== null) {
            $this->prepareChild($product, $child);
            $child->setFinalPrice(null);
            $base = (float) $child->getFinalPrice($qty);
        } else {
            $from = $this->getFromPrice($product, $qty);
            $base = $from !== null ? (float) $from['final'] : 0.0;
        }

        $product->setFinalPrice($base);
        Mage::dispatchEvent('catalog_product_get_final_price', ['product' => $product, 'qty' => $qty]);
        $finalPrice = $product->getData('final_price');
        $base = $finalPrice === null ? 0.0 : (float) $finalPrice;

        $finalPrice = $this->_applyOptionsPrice($product, $qty, $base);
        $finalPrice = max(0, $finalPrice);
        $product->setFinalPrice($finalPrice);

        return $finalPrice;
    }

    public function isChildPriceMode(?int $storeId = null, ?Mage_Catalog_Model_Product $product = null): bool
    {
        /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
        $helper = Mage::helper('configurablechildprice');
        if ($product !== null) {
            return $helper->isChildPriceModeForProduct($product, $storeId);
        }
        return $helper->isEnabled($storeId);
    }

    public function getSelectedChild(Mage_Catalog_Model_Product $parent): ?Mage_Catalog_Model_Product
    {
        $simpleOption = $parent->getCustomOption('simple_product');
        if ($simpleOption !== null) {
            $value = $simpleOption->getValue();
            if ($value !== null && $value !== '') {
                $childId = (int) $value;
                if ($childId > 0) {
                    $child = $this->getChildById($childId, $parent);
                    if ($child !== null) {
                        if ($simpleOption instanceof Mage_Sales_Model_Quote_Item_Option) {
                            $simpleOption->setProduct($child);
                        }
                        return $child;
                    }
                }
            }
        }

        $attributesOption = $parent->getCustomOption('attributes');
        if ($attributesOption !== null) {
            $value = $attributesOption->getValue();
            if ($value !== null && $value !== '') {
                $selectedAttributes = Mage::helper('core/string')->unserialize($value);
                if (is_array($selectedAttributes) && $selectedAttributes !== []) {
                    $attributes = [];
                    foreach ($selectedAttributes as $attributeId => $attributeValue) {
                        if (!is_scalar($attributeValue)) {
                            continue;
                        }
                        $attributes[(int) $attributeId] = (string) $attributeValue;
                    }
                    if ($attributes !== []) {
                        /** @var Mage_Catalog_Model_Product_Type_Configurable $typeInstance */
                        $typeInstance = $parent->getTypeInstance(true);
                        $match = $typeInstance->getProductByAttributes($attributes, $parent);
                        if ($match !== null && $match->getId()) {
                            $child = $this->getChildById((int) $match->getId(), $parent);
                            if ($child !== null) {
                                if ($attributesOption instanceof Mage_Sales_Model_Quote_Item_Option) {
                                    $attributesOption->setProduct($child);
                                }
                                return $child;
                            }
                        }
                    }
                }
            }
        }

        return null;
    }

    public function getChildById(int $childId, Mage_Catalog_Model_Product $parent): ?Mage_Catalog_Model_Product
    {
        if ($childId <= 0 || !$parent->getId()) {
            return null;
        }

        $child = Mage::getModel('catalog/product')
            ->setStoreId($parent->getStoreId())
            ->load($childId);
        if (!$child instanceof Mage_Catalog_Model_Product || !$child->getId()) {
            return null;
        }
        if (!in_array($child->getTypeId(), [
            Mage_Catalog_Model_Product_Type::TYPE_SIMPLE,
            Mage_Catalog_Model_Product_Type::TYPE_VIRTUAL,
        ], true)) {
            return null;
        }
        if (!$this->isChildOfParent((int) $parent->getId(), $childId)) {
            return null;
        }

        return $child;
    }

    /**
     * @return list<Mage_Catalog_Model_Product>
     */
    public function getChildren(Mage_Catalog_Model_Product $parent, bool $availableOnly = false): array
    {
        if (!$parent->getId()) {
            return [];
        }

        $store = $parent->getStore() ?? Mage::app()->getStore($parent->getStoreId());
        $websiteId = (int) $store->getWebsiteId();
        if ($websiteId <= 0) {
            return [];
        }

        /** @var Mage_Catalog_Model_Product_Type_Configurable $typeInstance */
        $typeInstance = $parent->getTypeInstance(true);
        $typeInstance->setStoreFilter($store, $parent);
        $attributeCodes = [];
        foreach ($typeInstance->getConfigurableAttributesAsArray($parent) as $attribute) {
            $attributeCodes[] = (string) $attribute['attribute_code'];
        }

        $collection = $typeInstance->getUsedProductCollection($parent)
            ->setStoreId((int) $store->getId())
            ->addAttributeToSelect(array_values(array_unique(array_merge(
                ['name', 'price', 'special_price', 'special_from_date', 'special_to_date', 'tax_class_id', 'status'],
                $attributeCodes,
            ))))
            ->addWebsiteFilter($websiteId)
            ->addAttributeToFilter('status', Mage_Catalog_Model_Product_Status::STATUS_ENABLED)
            ->addFilterByRequiredOptions();

        $children = [];
        foreach ($collection as $child) {
            if (!$child instanceof Mage_Catalog_Model_Product) {
                continue;
            }
            if ($availableOnly && !$this->isChildAvailable($child)) {
                continue;
            }
            $children[] = $child;
        }
        return $children;
    }

    public function isChildAvailable(Mage_Catalog_Model_Product $child): bool
    {
        $stockItem = $child->getStockItem();
        $stockItem ??= Mage::getModel('cataloginventory/stock_item')->loadByProduct($child);
        return $stockItem === null || $stockItem === false || (bool) $stockItem->getIsInStock();
    }

    /**
     * @return array<int, ChildPrice>
     */
    public function getChildPrices(
        Mage_Catalog_Model_Product $parent,
        ?float $qty = null,
        bool $availableOnly = false,
    ): array {
        $parentId = (int) $parent->getId();
        if ($parentId > 0 && isset(self::$processingParentIds[$parentId])) {
            return [];
        }
        if ($parentId > 0) {
            self::$processingParentIds[$parentId] = true;
        }

        try {
            $prices = [];
            foreach ($this->getChildren($parent, $availableOnly) as $child) {
                $prices[(int) $child->getId()] = $this->calculateChildPrice($parent, $child, $qty);
            }
            return $prices;
        } finally {
            if ($parentId > 0) {
                unset(self::$processingParentIds[$parentId]);
            }
        }
    }

    /**
     * @return ChildPrice|null
     */
    public function getFromPrice(Mage_Catalog_Model_Product $parent, ?float $qty = null): ?array
    {
        $prices = $this->getChildPrices($parent, $qty, true);
        if ($prices === []) {
            $prices = $this->getChildPrices($parent, $qty);
        }
        if ($prices === []) {
            return null;
        }

        $best = null;
        $bestId = 0;
        foreach ($prices as $childId => $price) {
            if ($best === null) {
                $best = $price;
                $bestId = $childId;
                continue;
            }
            $compare = round($price['final'], 4) <=> round($best['final'], 4);
            if ($compare === 0) {
                $compare = round($price['regular'], 4) <=> round($best['regular'], 4);
            }
            if ($compare === 0) {
                $compare = $childId <=> $bestId;
            }
            if ($compare < 0) {
                $best = $price;
                $bestId = $childId;
            }
        }

        return $best;
    }

    /**
     * @return array<int, VariantPrice>
     */
    public function getVariantPriceMap(Mage_Catalog_Model_Product $parent): array
    {
        $prices = $this->getChildPrices($parent);
        if ($prices === []) {
            return [];
        }

        /** @var Mage_Catalog_Model_Product_Type_Configurable $typeInstance */
        $typeInstance = $parent->getTypeInstance(true);
        $attributeCodes = [];
        foreach ($typeInstance->getConfigurableAttributesAsArray($parent) as $attribute) {
            $attributeCodes[] = (string) $attribute['attribute_code'];
        }

        $variants = [];
        foreach ($this->getChildren($parent) as $child) {
            $childId = (int) $child->getId();
            if (!isset($prices[$childId])) {
                continue;
            }
            $attributes = [];
            foreach ($attributeCodes as $code) {
                $value = $child->getData($code);
                if (is_int($value) || is_string($value)) {
                    $attributes[$code] = $value;
                } elseif (is_float($value)) {
                    $attributes[$code] = (int) $value;
                } else {
                    $attributes[$code] = '';
                }
            }
            $variants[$childId] = [
                'final' => $prices[$childId]['final'],
                'regular' => $prices[$childId]['regular'],
                'attributes' => $attributes,
            ];
        }
        return $variants;
    }

    /**
     * Apply store, website and customer group of the parent to the child.
     */
    public function prepareChild(Mage_Catalog_Model_Product $parent, Mage_Catalog_Model_Product $child): Mage_Catalog_Model_Product
    {
        $storeId = $parent->getStoreId();
        if ($storeId !== null && (int) $child->getStoreId() !== $storeId) {
            $child->setStoreId($storeId);
        }
        $customerGroupId = $parent->getCustomerGroupId();
        if ($customerGroupId !== null) {
            $child->setCustomerGroupId($customerGroupId);
        }
        return $child;
    }

    /**
     * @return ChildPrice
     */
    private function calculateChildPrice(
        Mage_Catalog_Model_Product $parent,
        Mage_Catalog_Model_Product $child,
        ?float $qty,
    ): array {
        $this->prepareChild($parent, $child);
        $child->setFinalPrice(null);
        return [
            'final' => (float) $child->getFinalPrice($qty),
            'regular' => (float) ($child->getPrice() ?? 0.0),
        ];
    }

    private function isChildOfParent(int $parentId, int $childId): bool
    {
        $parentIds = Mage::getResourceSingleton('catalog/product_type_configurable')->getParentIdsByChild($childId);
        return in_array($parentId, array_map(intval(...), $parentIds), true);
    }
}
