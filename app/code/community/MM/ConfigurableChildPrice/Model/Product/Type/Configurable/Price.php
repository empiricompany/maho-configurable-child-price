<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

/**
 * @phpstan-type ChildPrice array{final: float, regular: float, raw_final: float}
 * @phpstan-type VariantPrice array{final: float, regular: float, raw_final: float, attributes: array<string, int|string>}
 */
class MM_ConfigurableChildPrice_Model_Product_Type_Configurable_Price extends Mage_Catalog_Model_Product_Type_Configurable_Price
{
    /**
     * Reentrancy guard for parent products currently being priced from their children.
     *
     * @var array<int, true>
     */
    private static array $processingParentIds = [];

    /** @var \WeakMap<Mage_Catalog_Model_Product, array<string, mixed>>|null */
    private static ?\WeakMap $priceCache = null;

    #[\Override]
    public function getFinalPrice(?float $qty, Mage_Catalog_Model_Product $product): float
    {
        if (!$this->isChildPriceMode($product->getStoreId(), $product)) {
            return parent::getFinalPrice($qty, $product);
        }

        if (is_null($qty) && !is_null($product->getCalculatedFinalPrice())) {
            return $product->getCalculatedFinalPrice();
        }

        $child = $this->getSelectedChild($product, !$this->isQuoteItemProduct($product));
        if ($child !== null) {
            $base = $this->calculateRawChildFinalPrice($product, $child, $qty);
            $base = $this->applyParentCatalogRule($product, $base, $qty, $product);
        } else {
            $from = $this->getFromPrice($product, $qty);
            $base = $from !== null
                ? (float) $from['final']
                : $this->applyParentCatalogRule($product, 0.0, $qty, $product);
        }

        $product->setFinalPrice($base);
        $finalPrice = $this->_applyOptionsPrice($product, $qty, $base);
        $finalPrice = max(0, $finalPrice);
        $product->setFinalPrice($finalPrice);

        return $finalPrice;
    }

    #[\Override]
    public function getChildFinalPrice(
        Mage_Catalog_Model_Product $product,
        ?float $productQty,
        Mage_Catalog_Model_Product $childProduct,
        ?float $childProductQty,
    ): float {
        if (!$this->isChildPriceMode($product->getStoreId(), $product)) {
            return parent::getChildFinalPrice($product, $productQty, $childProduct, $childProductQty);
        }

        return $this->getEffectiveChildFinalPrice($product, $childProduct, $childProductQty);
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

    public function getSelectedChild(
        Mage_Catalog_Model_Product $parent,
        bool $requireStorefrontEligibility = true,
    ): ?Mage_Catalog_Model_Product {
        $simpleOption = $parent->getCustomOption('simple_product');
        if ($simpleOption !== null) {
            $value = $simpleOption->getValue();
            if ($value !== null && $value !== '') {
                $childId = (int) $value;
                if ($childId > 0) {
                    $child = $this->getChildById($childId, $parent, $requireStorefrontEligibility);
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
                            $child = $this->getChildById(
                                (int) $match->getId(),
                                $parent,
                                $requireStorefrontEligibility,
                            );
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

    public function getChildById(
        int $childId,
        Mage_Catalog_Model_Product $parent,
        bool $requireStorefrontEligibility = true,
    ): ?Mage_Catalog_Model_Product {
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
        if ($requireStorefrontEligibility && !$this->isChildStorefrontEligible($parent, $child)) {
            return null;
        }

        return $child;
    }

    private function isChildStorefrontEligible(
        Mage_Catalog_Model_Product $parent,
        Mage_Catalog_Model_Product $child,
    ): bool {
        if ((int) $child->getStatus() !== Mage_Catalog_Model_Product_Status::STATUS_ENABLED) {
            return false;
        }
        if ((bool) $child->getRequiredOptions()) {
            return false;
        }

        $store = $this->resolveStore($parent);
        if ($store === null) {
            return false;
        }
        $websiteId = (int) $store->getWebsiteId();
        if ($websiteId <= 0 || !in_array($websiteId, $child->getWebsiteIds(), true)) {
            return false;
        }

        return true;
    }

    public function isQuoteItemProduct(Mage_Catalog_Model_Product $product): bool
    {
        return $product->getCustomOption('simple_product') instanceof Mage_Sales_Model_Quote_Item_Option
            || $product->getCustomOption('attributes') instanceof Mage_Sales_Model_Quote_Item_Option;
    }

    /**
     * @return list<Mage_Catalog_Model_Product>
     */
    public function getChildren(Mage_Catalog_Model_Product $parent, bool $availableOnly = false): array
    {
        if (!$parent->getId()) {
            return [];
        }

        $cacheKey = $this->cacheKey($parent, 'children', null, $availableOnly);
        [$cached, $value] = $this->getCached($parent, $cacheKey);
        if ($cached && is_array($value)) {
            /** @var list<Mage_Catalog_Model_Product> $value */
            return $value;
        }

        $store = $this->resolveStore($parent);
        if ($store === null) {
            Mage::log(
                sprintf('Configurable child price: no store scope for product %d.', (int) $parent->getId()),
                Mage::LOG_WARNING,
            );
            return [];
        }
        $websiteId = (int) $store->getWebsiteId();

        /** @var Mage_Catalog_Model_Product_Type_Configurable $typeInstance */
        $typeInstance = $parent->getTypeInstance(true);
        $typeInstance->setStoreFilter($store, $parent);
        $attributeCodes = [];
        foreach ($typeInstance->getConfigurableAttributesAsArray($parent) as $attribute) {
            $attributeCodes[] = (string) $attribute['attribute_code'];
        }

        $collection = $typeInstance->getUsedProductCollection($parent)
            ->setStoreId((int) $store->getId())
            ->setFlag('require_stock_items', true)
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
        $this->setCached($parent, $cacheKey, $children);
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
        $cacheKey = $this->cacheKey($parent, 'child_prices', $qty, $availableOnly);
        [$cached, $value] = $this->getCached($parent, $cacheKey);
        if ($cached && is_array($value)) {
            return $value;
        }
        if ($parentId > 0) {
            self::$processingParentIds[$parentId] = true;
        }

        try {
            $prices = [];
            foreach ($this->getChildren($parent, $availableOnly) as $child) {
                $prices[(int) $child->getId()] = $this->calculateChildPrice($parent, $child, $qty);
            }
            $this->setCached($parent, $cacheKey, $prices);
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
        $cacheKey = $this->cacheKey($parent, 'from_price', $qty);
        [$cached, $value] = $this->getCached($parent, $cacheKey);
        if ($cached) {
            /** @var ChildPrice|null $value */
            return $value;
        }

        $children = $this->getChildren($parent);
        $prices = $this->getChildPrices($parent, $qty);
        if ($prices === []) {
            $this->setCached($parent, $cacheKey, null);
            return null;
        }

        $availableIds = [];
        $allIds = [];
        foreach ($children as $child) {
            $childId = (int) $child->getId();
            if (!isset($prices[$childId])) {
                continue;
            }
            $allIds[] = $childId;
            if ($this->isChildAvailable($child)) {
                $availableIds[] = $childId;
            }
        }
        $candidateIds = $availableIds !== [] ? $availableIds : $allIds;

        $best = null;
        $bestId = 0;
        foreach ($candidateIds as $childId) {
            $price = $prices[$childId];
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
        $this->setCached($parent, $cacheKey, $best);
        return $best;
    }

    /**
     * @return array<int, VariantPrice>
     */
    public function getVariantPriceMap(Mage_Catalog_Model_Product $parent): array
    {
        $cacheKey = $this->cacheKey($parent, 'variant_map');
        [$cached, $value] = $this->getCached($parent, $cacheKey);
        if ($cached && is_array($value)) {
            return $value;
        }

        $prices = $this->getChildPrices($parent);
        if ($prices === []) {
            $this->setCached($parent, $cacheKey, []);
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
                'raw_final' => $prices[$childId]['raw_final'],
                'attributes' => $attributes,
            ];
        }
        $this->setCached($parent, $cacheKey, $variants);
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
     * Active parent catalog rule row for the parent product, with its end date when present.
     *
     * @return array{price: float, end_date: ?string}|null
     */
    public function getParentCatalogRuleData(Mage_Catalog_Model_Product $parent): ?array
    {
        $parentId = (int) $parent->getId();
        if ($parentId <= 0) {
            return null;
        }

        $customerGroupId = $parent->getCustomerGroupId();
        if ($customerGroupId === null) {
            /** @var Mage_Customer_Helper_Data $customerHelper */
            $customerHelper = Mage::helper('customer');
            $customerGroupId = (int) $customerHelper->getCurrentGroupId();
        }
        $cacheKey = $this->cacheKey($parent, 'catalog_rule', null) . '|' . (int) $customerGroupId;
        [$cached, $value] = $this->getCached($parent, $cacheKey);
        if ($cached) {
            /** @var array{price: float, end_date: ?string}|null $value */
            return $value;
        }

        $store = $this->resolveStore($parent);
        if ($store === null) {
            $this->setCached($parent, $cacheKey, null);
            return null;
        }
        $websiteId = (int) $store->getWebsiteId();
        if ($websiteId <= 0) {
            $this->setCached($parent, $cacheKey, null);
            return null;
        }

        $locale = Mage::app()->getLocale();
        $date = (string) $locale->formatDateForDb($locale->utcToStore($store), false);
        /** @var Mage_CatalogRule_Model_Resource_Rule_Product_Price_Collection $collection */
        $collection = Mage::getResourceModel('catalogrule/rule_product_price_collection');
        $collection->addFieldToFilter('rule_date', $date)
            ->addFieldToFilter('website_id', $websiteId)
            ->addFieldToFilter('customer_group_id', (int) $customerGroupId)
            ->addFieldToFilter('product_id', $parentId)
            ->setPageSize(1);
        $row = $collection->getFirstItem();
        if (!$row || !$row->getId() || $row->getData('rule_price') === null) {
            $this->setCached($parent, $cacheKey, null);
            return null;
        }

        $endDate = $row->getData('earliest_end_date');
        $result = [
            'price' => (float) $row->getData('rule_price'),
            'end_date' => is_string($endDate) && $endDate !== '' && !str_starts_with($endDate, '0000')
                ? substr($endDate, 0, 10)
                : null,
        ];
        $this->setCached($parent, $cacheKey, $result);
        return $result;
    }

    /**
     * Effective final price of the child for the parent, including the parent catalog price rules.
     */
    public function getEffectiveChildFinalPrice(
        Mage_Catalog_Model_Product $parent,
        Mage_Catalog_Model_Product $child,
        ?float $qty = null,
    ): float {
        $finalPrice = $this->calculateRawChildFinalPrice($parent, $child, $qty);
        $finalPrice = $this->applyParentCatalogRule($parent, $finalPrice, $qty);

        return max(0.0, $finalPrice);
    }

    private function calculateRawChildFinalPrice(
        Mage_Catalog_Model_Product $parent,
        Mage_Catalog_Model_Product $child,
        ?float $qty,
    ): float {
        $this->prepareChild($parent, $child);
        $child->setFinalPrice(null);

        return (float) $child->getFinalPrice($qty);
    }

    private function applyParentCatalogRule(
        Mage_Catalog_Model_Product $parent,
        float $childFinal,
        ?float $qty = null,
        ?Mage_Catalog_Model_Product $target = null,
    ): float {
        $pricedProduct = $target ?? clone $parent;
        $pricedProduct->setFinalPrice($childFinal);
        Mage::dispatchEvent('catalog_product_get_final_price', [
            'product' => $pricedProduct,
            'qty' => $qty,
        ]);
        $final = $pricedProduct->getData('final_price');

        return $final === null ? $childFinal : (float) $final;
    }

    /**
     * @return ChildPrice
     */
    private function calculateChildPrice(
        Mage_Catalog_Model_Product $parent,
        Mage_Catalog_Model_Product $child,
        ?float $qty,
    ): array {
        $rawFinal = $this->calculateRawChildFinalPrice($parent, $child, $qty);
        $final = max(0.0, $this->applyParentCatalogRule($parent, $rawFinal, $qty));
        return [
            'final' => $final,
            'regular' => (float) ($child->getPrice() ?? 0.0),
            'raw_final' => max(0.0, $rawFinal),
        ];
    }

    private function resolveStore(Mage_Catalog_Model_Product $parent): ?Mage_Core_Model_Store
    {
        $productStoreId = (int) $parent->getStoreId();
        if ($productStoreId > 0) {
            $store = $parent->getStore() ?? Mage::app()->getStore($productStoreId);
            if ((int) $store->getWebsiteId() > 0) {
                return $store;
            }
        }
        $currentStore = Mage::app()->getStore();
        if ((int) $currentStore->getWebsiteId() > 0) {
            return $currentStore;
        }
        $defaultWebsite = Mage::app()->getWebsite(true);
        if ($defaultWebsite instanceof Mage_Core_Model_Website) {
            $defaultStore = $defaultWebsite->getDefaultStore();
            if ($defaultStore instanceof Mage_Core_Model_Store && (int) $defaultStore->getWebsiteId() > 0) {
                return $defaultStore;
            }
        }
        return null;
    }

    private function cacheKey(
        Mage_Catalog_Model_Product $parent,
        string $name,
        ?float $qty = null,
        bool $availableOnly = false,
    ): string {
        return implode('|', [
            $name,
            (int) $parent->getStoreId(),
            (int) ($parent->getCustomerGroupId() ?? -1),
            $qty === null ? 'n' : sprintf('%.4F', $qty),
            $availableOnly ? '1' : '0',
        ]);
    }

    /**
     * @return array{0: bool, 1: mixed}
     */
    private function getCached(Mage_Catalog_Model_Product $parent, string $key): array
    {
        if (self::$priceCache === null) {
            return [false, null];
        }
        $cache = self::$priceCache[$parent] ?? [];
        return array_key_exists($key, $cache) ? [true, $cache[$key]] : [false, null];
    }

    private function setCached(Mage_Catalog_Model_Product $parent, string $key, mixed $value): void
    {
        self::$priceCache ??= new \WeakMap();
        $cache = self::$priceCache[$parent] ?? [];
        $cache[$key] = $value;
        self::$priceCache[$parent] = $cache;
    }

    private function isChildOfParent(int $parentId, int $childId): bool
    {
        $parentIds = Mage::getResourceSingleton('catalog/product_type_configurable')->getParentIdsByChild($childId);
        return in_array($parentId, array_map(intval(...), $parentIds), true);
    }
}
