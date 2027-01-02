<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

/**
 * @phpstan-type ChildPrice array{final: float, regular: float, raw_final: float}
 * @phpstan-type VariantPrice array{final: float, regular: float, raw_final: float, available: bool, attributes: array<string, int|string>}
 * @phpstan-type ParentCatalogRule array{price: float, end_date: ?string}
 * @phpstan-type ParentRuleStep array{operator: string, amount: float, stop: bool, end_date: ?string}
 */
class MM_ConfigurableChildPrice_Model_Product_Type_Configurable_Price extends Mage_Catalog_Model_Product_Type_Configurable_Price
{
    public const float UNIT_QTY = 1.0;

    private const string OPTION_VALIDATION_DATA = '_configurable_child_price_option_validation';

    /**
     * Reentrancy guard for parent products currently being priced from their children.
     *
     * @var array<int, true>
     */
    private static array $processingParentIds = [];

    /** @var \WeakMap<Mage_Catalog_Model_Product, array<string, list<Mage_Catalog_Model_Product>>>|null */
    private static ?\WeakMap $childrenCache = null;

    /** @var \WeakMap<Mage_Catalog_Model_Product, array<string, array<int, ChildPrice>>>|null */
    private static ?\WeakMap $childPricesCache = null;

    /** @var \WeakMap<Mage_Catalog_Model_Product, array<string, ChildPrice|false>>|null */
    private static ?\WeakMap $fromPriceCache = null;

    /** @var \WeakMap<Mage_Catalog_Model_Product, array<string, array<int, VariantPrice>>>|null */
    private static ?\WeakMap $variantPricesCache = null;

    /** @var \WeakMap<Mage_Catalog_Model_Product, array<string, list<ParentRuleStep>>>|null */
    private static ?\WeakMap $parentRulesCache = null;

    #[\Override]
    public function getFinalPrice(?float $qty, Mage_Catalog_Model_Product $product): float
    {
        if (!$this->isChildPriceMode($product->getStoreId(), $product)) {
            return parent::getFinalPrice($qty, $product);
        }

        if (is_null($qty) && !is_null($product->getCalculatedFinalPrice())) {
            return $product->getCalculatedFinalPrice();
        }

        $isQuoteItem = $this->isQuoteItemProduct($product);
        $effectiveQty = $qty;
        if ($effectiveQty === null && !$isQuoteItem) {
            $effectiveQty = self::UNIT_QTY;
        }
        $selectedQuoteVariant = $isQuoteItem && $this->hasSelectedQuoteVariant($product);
        $child = $this->getSelectedChild($product, !$isQuoteItem);
        if ($child === null && $selectedQuoteVariant) {
            $child = $this->getQuoteSelectedChildFallback($product);
        }
        if ($child !== null) {
            $raw = $this->calculateRawChildFinalPrice($product, $child, $effectiveQty);
            $rulePrice = $this->applyParentCatalogRule($product, (float) ($child->getPrice() ?? 0.0))['price'];
            $base = min($raw, $rulePrice);
        } elseif ($selectedQuoteVariant) {
            $base = $this->applyParentCatalogRule(
                $product,
                max(0.0, (float) ($product->getPrice() ?? 0.0)),
            )['price'];
        } else {
            $from = $this->getFromPrice($product, $effectiveQty);
            $base = $from !== null
                ? (float) $from['final']
                : $this->applyParentCatalogRule($product, 0.0)['price'];
        }

        $product->setFinalPrice($base);
        $finalPrice = $this->_applyOptionsPrice($product, $effectiveQty, $base);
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
                    if ($simpleOption instanceof Mage_Sales_Model_Quote_Item_Option) {
                        $child = $this->getValidatedOptionProduct(
                            $parent,
                            $childId,
                            $simpleOption,
                            $requireStorefrontEligibility,
                        );
                        if ($child !== null) {
                            return $child;
                        }
                    }
                    $child = $this->getChildById($childId, $parent, $requireStorefrontEligibility);
                    if ($child !== null) {
                        if ($simpleOption instanceof Mage_Sales_Model_Quote_Item_Option) {
                            $child->setData(
                                self::OPTION_VALIDATION_DATA,
                                $this->optionValidationKey($parent, $requireStorefrontEligibility),
                            );
                            $simpleOption->setProduct($child);
                        }
                        return $child;
                    }
                    // A stored simple_product id is binding; attributes may now resolve a different child.
                    return null;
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
                            $childId = (int) $match->getId();
                            if ($attributesOption instanceof Mage_Sales_Model_Quote_Item_Option) {
                                $child = $this->getValidatedOptionProduct(
                                    $parent,
                                    $childId,
                                    $attributesOption,
                                    $requireStorefrontEligibility,
                                );
                                if ($child !== null) {
                                    return $child;
                                }
                            }
                            $child = $this->getChildById(
                                $childId,
                                $parent,
                                $requireStorefrontEligibility,
                            );
                            if ($child !== null) {
                                if ($attributesOption instanceof Mage_Sales_Model_Quote_Item_Option) {
                                    $child->setData(
                                        self::OPTION_VALIDATION_DATA,
                                        $this->optionValidationKey($parent, $requireStorefrontEligibility),
                                    );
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
        $allowedTypesNode = Mage::app()->getConfig()?->getNode(
            Mage_Catalog_Helper_Product_Configuration::XML_PATH_CONFIGURABLE_ALLOWED_TYPES,
        );
        $allowedTypes = $allowedTypesNode ? array_keys((array) $allowedTypesNode->asArray()) : [];
        if (!in_array($child->getTypeId(), $allowedTypes, true)) {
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
     * Whether a quote item carries an explicit variant selection. A quote item with selection data that is no
     * longer valid must not fall back to the cheapest child price.
     */
    public function hasSelectedQuoteVariant(Mage_Catalog_Model_Product $product): bool
    {
        $simpleOption = $product->getCustomOption('simple_product');
        if ($simpleOption instanceof Mage_Sales_Model_Quote_Item_Option
            && trim((string) $simpleOption->getValue()) !== ''
        ) {
            return true;
        }
        $attributesOption = $product->getCustomOption('attributes');
        if ($attributesOption instanceof Mage_Sales_Model_Quote_Item_Option) {
            $value = $attributesOption->getValue();
            if ($value !== null && $value !== '') {
                $attributes = Mage::helper('core/string')->unserialize((string) $value);
                if (is_array($attributes) && $attributes !== []) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Price a quote selection whose child is no longer associated with the parent using the selected
     * child that still exists, so the cart does not switch to another child's price.
     */
    public function getQuoteSelectedChildFallback(Mage_Catalog_Model_Product $parent): ?Mage_Catalog_Model_Product
    {
        $simpleOption = $parent->getCustomOption('simple_product');
        if ($simpleOption instanceof Mage_Sales_Model_Quote_Item_Option) {
            $optionProduct = $simpleOption->getProduct();
            if ($optionProduct instanceof Mage_Catalog_Model_Product && $optionProduct->getId()) {
                $child = $this->prepareQuoteFallbackChild($parent, $optionProduct);
                if ($child !== null) {
                    return $child;
                }
            }
            $childId = (int) $simpleOption->getValue();
            if ($childId > 0) {
                $child = Mage::getModel('catalog/product')
                    ->setStoreId($parent->getStoreId())
                    ->load($childId);
                if ($child instanceof Mage_Catalog_Model_Product && $child->getId()) {
                    $child = $this->prepareQuoteFallbackChild($parent, $child);
                    if ($child !== null) {
                        return $child;
                    }
                }
            }
        }

        $attributesOption = $parent->getCustomOption('attributes');
        if ($attributesOption instanceof Mage_Sales_Model_Quote_Item_Option) {
            $optionProduct = $attributesOption->getProduct();
            if ($optionProduct instanceof Mage_Catalog_Model_Product && $optionProduct->getId()) {
                $child = $this->prepareQuoteFallbackChild($parent, $optionProduct);
                if ($child !== null) {
                    return $child;
                }
            }
            $childId = (int) $attributesOption->getProductId();
            if ($childId > 0) {
                $child = Mage::getModel('catalog/product')
                    ->setStoreId($parent->getStoreId())
                    ->load($childId);
                if ($child instanceof Mage_Catalog_Model_Product && $child->getId()) {
                    return $this->prepareQuoteFallbackChild($parent, $child);
                }
            }
        }

        return null;
    }

    private function prepareQuoteFallbackChild(
        Mage_Catalog_Model_Product $parent,
        Mage_Catalog_Model_Product $child,
    ): ?Mage_Catalog_Model_Product {
        if ((int) $child->getId() <= 0 || (int) $child->getId() === (int) $parent->getId()) {
            return null;
        }
        $allowedTypesNode = Mage::app()->getConfig()?->getNode(
            Mage_Catalog_Helper_Product_Configuration::XML_PATH_CONFIGURABLE_ALLOWED_TYPES,
        );
        $allowedTypes = $allowedTypesNode ? array_keys((array) $allowedTypesNode->asArray()) : [];
        if (!in_array($child->getTypeId(), $allowedTypes, true)) {
            return null;
        }
        return $this->prepareChild($parent, $child);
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
        $cached = $this->getCachedChildren($parent, $cacheKey);
        if ($cached !== null) {
            return $cached;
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
            ->addFilterByRequiredOptions()
            ->addTierGroupAndRulePrices($this->resolveCustomerGroupId($parent));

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
        $this->setCachedChildren($parent, $cacheKey, $children);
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
        ?float $qty = self::UNIT_QTY,
        bool $availableOnly = false,
    ): array {
        $parentId = (int) $parent->getId();
        if ($parentId > 0 && isset(self::$processingParentIds[$parentId])) {
            return [];
        }
        $cacheKey = $this->cacheKey($parent, 'child_prices', $qty, $availableOnly);
        $cached = $this->getCachedChildPrices($parent, $cacheKey);
        if ($cached !== null) {
            return $cached;
        }
        if ($parentId > 0) {
            self::$processingParentIds[$parentId] = true;
        }

        try {
            $prices = [];
            foreach ($this->getChildren($parent, $availableOnly) as $child) {
                $prices[(int) $child->getId()] = $this->calculateChildPrice($parent, $child, $qty);
            }
            $this->setCachedChildPrices($parent, $cacheKey, $prices);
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
    public function getFromPrice(Mage_Catalog_Model_Product $parent, ?float $qty = self::UNIT_QTY): ?array
    {
        $cacheKey = $this->cacheKey($parent, 'from_price', $qty);
        $cached = $this->getCachedFromPrice($parent, $cacheKey);
        if ($cached === false) {
            return null;
        }
        if ($cached !== null) {
            return $cached;
        }

        $candidates = $this->getFromPriceCandidates($parent, $qty);
        if ($candidates['prices'] === []) {
            $this->setCachedFromPrice($parent, $cacheKey, false);
            return null;
        }

        $best = $this->getCheapestPrice($candidates['prices'], $candidates['candidate_ids']);
        $this->setCachedFromPrice($parent, $cacheKey, $best ?? false);
        return $best;
    }

    public function getFromPriceChild(
        Mage_Catalog_Model_Product $parent,
        ?float $qty = self::UNIT_QTY,
    ): ?Mage_Catalog_Model_Product {
        $candidates = $this->getFromPriceCandidates($parent, $qty);
        $best = $this->getCheapestPrice($candidates['prices'], $candidates['candidate_ids']);
        if ($best === null) {
            return null;
        }
        $bestId = null;
        foreach ($candidates['candidate_ids'] as $childId) {
            $price = $candidates['prices'][$childId];
            if (abs($price['final'] - $best['final']) > 0.00005
                || abs($price['regular'] - $best['regular']) > 0.00005
            ) {
                continue;
            }
            if ($bestId === null || $childId < $bestId) {
                $bestId = $childId;
            }
        }
        return $bestId !== null ? ($candidates['children'][$bestId] ?? null) : null;
    }

    /**
     * Whether Price History is enabled in override mode for this product's store and customer group.
     * In that mode the module only announces reductions backed by the main product's history.
     */
    public function isPriceHistoryOverrideActive(Mage_Catalog_Model_Product $parent): bool
    {
        $store = $this->resolveStore($parent);
        if ($store === null) {
            return false;
        }
        if (!Mage::helper('core')->isModuleEnabled('Maho_PriceHistory')
            || !class_exists('Maho_PriceHistory_Model_Applier')
        ) {
            return false;
        }
        $applier = Mage::getSingleton('pricehistory/applier');
        if (!$applier instanceof Maho_PriceHistory_Model_Applier) {
            return false;
        }
        return $applier->isApplicable($store, $this->resolveCustomerGroupId($parent));
    }

    /**
     * Crossed-out price for a configurable child variant. Under Price History override the child
     * history is not a reliable history of the variant price once parent catalog rules apply, so the
     * variant announces no reduction. With native prices the child regular price is returned.
     */
    public function getVariantCrossedOutReferencePrice(
        Mage_Catalog_Model_Product $parent,
        float $regularPrice,
    ): ?float {
        return $this->isPriceHistoryOverrideActive($parent) ? null : $regularPrice;
    }

    /**
     * Return the crossed-out price and the display period for a product under Price History when it
     * overrides native prices, or the native regular price with no period otherwise. Null price means
     * the store hides the reduction.
     *
     * @return array{price: ?float, period_days: ?int}
     */
    public function getCrossedOutDisplayData(
        Mage_Catalog_Model_Product $parent,
        int $referenceProductId,
        float $finalPrice,
        float $regularPrice,
    ): array {
        if ($referenceProductId <= 0) {
            return ['price' => $regularPrice, 'period_days' => null];
        }
        $store = $this->resolveStore($parent);
        if ($store === null) {
            return ['price' => $regularPrice, 'period_days' => null];
        }
        if (!Mage::helper('core')->isModuleEnabled('Maho_PriceHistory')
            || !class_exists('Maho_PriceHistory_Model_Applier')
        ) {
            return ['price' => $regularPrice, 'period_days' => null];
        }
        $applier = Mage::getSingleton('pricehistory/applier');
        if (!$applier instanceof Maho_PriceHistory_Model_Applier) {
            return ['price' => $regularPrice, 'period_days' => null];
        }
        $customerGroupId = $this->resolveCustomerGroupId($parent);
        if (!$applier->isApplicable($store, $customerGroupId)) {
            return ['price' => $regularPrice, 'period_days' => null];
        }
        $reference = $applier->getReference($referenceProductId, $store, $customerGroupId);
        if (!$reference instanceof Maho_PriceHistory_Model_Reference) {
            return ['price' => null, 'period_days' => null];
        }
        $referenceFinal = $reference->getFinalPrice();
        if ($referenceFinal === null || abs($referenceFinal - $finalPrice) >= 0.005) {
            return ['price' => null, 'period_days' => null];
        }
        $referencePrice = $reference->getReferencePrice();
        if ($referencePrice === null) {
            return ['price' => null, 'period_days' => null];
        }
        return [
            'price' => (float) $referencePrice,
            'period_days' => $reference->getCoverageComplete()
                ? Mage::helper('pricehistory')->getPeriodDays($store->getWebsiteId())
                : 0,
        ];
    }

    /**
     * Return the crossed-out price for a product under Price History when it overrides native prices,
     * or the native regular price otherwise. Null means the store hides the reduction.
     */
    public function getCrossedOutReferencePrice(
        Mage_Catalog_Model_Product $parent,
        int $referenceProductId,
        float $finalPrice,
        float $regularPrice,
    ): ?float {
        return $this->getCrossedOutDisplayData($parent, $referenceProductId, $finalPrice, $regularPrice)['price'];
    }

    /**
     * @return array{
     *     children: array<int, Mage_Catalog_Model_Product>,
     *     prices: array<int, ChildPrice>,
     *     candidate_ids: list<int>
     * }
     */
    private function getFromPriceCandidates(
        Mage_Catalog_Model_Product $parent,
        ?float $qty = null,
    ): array {
        $prices = $this->getChildPrices($parent, $qty);
        $childrenById = [];
        $availableIds = [];
        $allIds = [];
        foreach ($this->getChildren($parent) as $child) {
            $childId = (int) $child->getId();
            if (!isset($prices[$childId])) {
                continue;
            }
            $childrenById[$childId] = $child;
            $allIds[] = $childId;
            if ($this->isChildAvailable($child)) {
                $availableIds[] = $childId;
            }
        }
        return [
            'children' => $childrenById,
            'prices' => $prices,
            'candidate_ids' => $availableIds !== [] ? $availableIds : $allIds,
        ];
    }

    /**
     * Return the cheapest price entry by final price, then regular price, then child ID.
     *
     * @template T of array{final: float, regular: float, ...}
     * @param array<int, T> $prices
     * @param list<int>|null $candidateIds
     * @return T|null
     */
    public function getCheapestPrice(array $prices, ?array $candidateIds = null): ?array
    {
        $ids = $candidateIds ?? array_map(intval(...), array_keys($prices));
        $bestId = null;
        foreach ($ids as $childId) {
            $childId = (int) $childId;
            if (!isset($prices[$childId])) {
                continue;
            }
            if ($bestId === null) {
                $bestId = $childId;
                continue;
            }
            $price = $prices[$childId];
            $best = $prices[$bestId];
            $compare = round($price['final'], 4) <=> round($best['final'], 4);
            if ($compare === 0) {
                $compare = round($price['regular'], 4) <=> round($best['regular'], 4);
            }
            if ($compare === 0) {
                $compare = $childId <=> $bestId;
            }
            if ($compare < 0) {
                $bestId = $childId;
            }
        }
        return $bestId !== null ? $prices[$bestId] : null;
    }

    /**
     * @return array<int, VariantPrice>
     */
    public function getVariantPriceMap(Mage_Catalog_Model_Product $parent): array
    {
        $cacheKey = $this->cacheKey($parent, 'variant_map');
        $cached = $this->getCachedVariantPrices($parent, $cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        $prices = $this->getChildPrices($parent, self::UNIT_QTY);
        if ($prices === []) {
            $this->setCachedVariantPrices($parent, $cacheKey, []);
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
                'available' => $this->isChildAvailable($child),
                'attributes' => $attributes,
            ];
        }
        $this->setCachedVariantPrices($parent, $cacheKey, $variants);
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
     * Compute the parent catalog rule price for a child base price.
     *
     * @return ParentCatalogRule
     */
    public function applyParentCatalogRule(Mage_Catalog_Model_Product $parent, float $price): array
    {
        $price = max(0.0, $price);
        if ((int) $parent->getId() <= 0) {
            return ['price' => $price, 'end_date' => null];
        }

        $store = $this->resolveStore($parent);
        if ($store === null) {
            return ['price' => $price, 'end_date' => null];
        }
        $websiteId = (int) $store->getWebsiteId();
        if ($websiteId <= 0) {
            return ['price' => $price, 'end_date' => null];
        }

        $customerGroupId = $this->resolveCustomerGroupId($parent);
        $rules = $this->getParentCatalogRules($parent, $store, $websiteId, $customerGroupId);
        if ($rules === []) {
            return ['price' => $price, 'end_date' => null];
        }

        $ruleResolver = Mage::getService('configurablechildprice/parent_price_rules');
        if (!$ruleResolver instanceof MM_ConfigurableChildPrice_Service_Parent_Price_Rules) {
            throw new \RuntimeException('The parent price rule resolver service is not available.');
        }
        return $ruleResolver->applyRules($rules, $price);
    }

    /**
     * @return list<ParentRuleStep>
     */
    private function getParentCatalogRules(
        Mage_Catalog_Model_Product $parent,
        Mage_Core_Model_Store $store,
        int $websiteId,
        int $customerGroupId,
    ): array {
        $cacheKey = $this->cacheKey($parent, 'parent_rules');
        $cached = $this->getCachedParentRules($parent, $cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        $timestamp = Mage::app()->getLocale()->utcToStore($store)->getTimestamp();
        $resource = Mage::getResourceSingleton('configurablechildprice/catalog_rule');
        if (!$resource instanceof MM_ConfigurableChildPrice_Model_Resource_Catalog_Rule) {
            return [];
        }
        $steps = $resource->getRuleStepsForProduct(
            $timestamp,
            $websiteId,
            $customerGroupId,
            (int) $parent->getId(),
        );
        $this->setCachedParentRules($parent, $cacheKey, $steps);

        return $steps;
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
        $rulePrice = $this->applyParentCatalogRule($parent, (float) ($child->getPrice() ?? 0.0))['price'];

        return max(0.0, min($finalPrice, $rulePrice));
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

    /**
     * @return ChildPrice
     */
    private function calculateChildPrice(
        Mage_Catalog_Model_Product $parent,
        Mage_Catalog_Model_Product $child,
        ?float $qty,
    ): array {
        $rawFinal = $this->calculateRawChildFinalPrice($parent, $child, $qty);
        $regular = (float) ($child->getPrice() ?? 0.0);
        $rulePrice = $this->applyParentCatalogRule($parent, $regular)['price'];
        $final = max(0.0, min($rawFinal, $rulePrice));
        return [
            'final' => $final,
            'regular' => $regular,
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

    private function resolveCustomerGroupId(Mage_Catalog_Model_Product $parent): int
    {
        $customerGroupId = $parent->getCustomerGroupId();
        if ($customerGroupId !== null) {
            return (int) $customerGroupId;
        }
        /** @var Mage_Customer_Helper_Data $customerHelper */
        $customerHelper = Mage::helper('customer');
        return (int) $customerHelper->getCurrentGroupId();
    }

    private function cacheKey(
        Mage_Catalog_Model_Product $parent,
        string $name,
        ?float $qty = null,
        bool $availableOnly = false,
    ): string {
        $store = $this->resolveStore($parent);

        return implode('|', [
            $name,
            $store !== null ? (int) $store->getId() : (int) $parent->getStoreId(),
            $store !== null ? (int) $store->getWebsiteId() : 0,
            $this->resolveCustomerGroupId($parent),
            $qty === null ? 'n' : sprintf('%.4F', $qty),
            $availableOnly ? '1' : '0',
        ]);
    }

    /**
     * @return list<Mage_Catalog_Model_Product>|null
     */
    private function getCachedChildren(Mage_Catalog_Model_Product $parent, string $key): ?array
    {
        if (self::$childrenCache === null) {
            return null;
        }
        $cache = self::$childrenCache[$parent] ?? [];
        return array_key_exists($key, $cache) ? $cache[$key] : null;
    }

    /**
     * @param list<Mage_Catalog_Model_Product> $children
     */
    private function setCachedChildren(Mage_Catalog_Model_Product $parent, string $key, array $children): void
    {
        self::$childrenCache ??= new \WeakMap();
        $cache = self::$childrenCache[$parent] ?? [];
        $cache[$key] = $children;
        self::$childrenCache[$parent] = $cache;
    }

    /**
     * @return array<int, ChildPrice>|null
     */
    private function getCachedChildPrices(Mage_Catalog_Model_Product $parent, string $key): ?array
    {
        if (self::$childPricesCache === null) {
            return null;
        }
        $cache = self::$childPricesCache[$parent] ?? [];
        return array_key_exists($key, $cache) ? $cache[$key] : null;
    }

    /**
     * @param array<int, ChildPrice> $prices
     */
    private function setCachedChildPrices(Mage_Catalog_Model_Product $parent, string $key, array $prices): void
    {
        self::$childPricesCache ??= new \WeakMap();
        $cache = self::$childPricesCache[$parent] ?? [];
        $cache[$key] = $prices;
        self::$childPricesCache[$parent] = $cache;
    }

    /**
     * @return ChildPrice|false|null false when the absence of a From price is cached
     */
    private function getCachedFromPrice(Mage_Catalog_Model_Product $parent, string $key): array|false|null
    {
        if (self::$fromPriceCache === null) {
            return null;
        }
        $cache = self::$fromPriceCache[$parent] ?? [];
        return array_key_exists($key, $cache) ? $cache[$key] : null;
    }

    /**
     * @param ChildPrice|false $price
     */
    private function setCachedFromPrice(
        Mage_Catalog_Model_Product $parent,
        string $key,
        array|false $price,
    ): void {
        self::$fromPriceCache ??= new \WeakMap();
        $cache = self::$fromPriceCache[$parent] ?? [];
        $cache[$key] = $price;
        self::$fromPriceCache[$parent] = $cache;
    }

    /**
     * @return array<int, VariantPrice>|null
     */
    private function getCachedVariantPrices(Mage_Catalog_Model_Product $parent, string $key): ?array
    {
        if (self::$variantPricesCache === null) {
            return null;
        }
        $cache = self::$variantPricesCache[$parent] ?? [];
        return array_key_exists($key, $cache) ? $cache[$key] : null;
    }

    /**
     * @param array<int, VariantPrice> $variants
     */
    private function setCachedVariantPrices(Mage_Catalog_Model_Product $parent, string $key, array $variants): void
    {
        self::$variantPricesCache ??= new \WeakMap();
        $cache = self::$variantPricesCache[$parent] ?? [];
        $cache[$key] = $variants;
        self::$variantPricesCache[$parent] = $cache;
    }

    /**
     * @return list<ParentRuleStep>|null
     */
    private function getCachedParentRules(Mage_Catalog_Model_Product $parent, string $key): ?array
    {
        if (self::$parentRulesCache === null) {
            return null;
        }
        $cache = self::$parentRulesCache[$parent] ?? [];
        return array_key_exists($key, $cache) ? $cache[$key] : null;
    }

    /**
     * @param list<ParentRuleStep> $rules
     */
    private function setCachedParentRules(Mage_Catalog_Model_Product $parent, string $key, array $rules): void
    {
        self::$parentRulesCache ??= new \WeakMap();
        $cache = self::$parentRulesCache[$parent] ?? [];
        $cache[$key] = $rules;
        self::$parentRulesCache[$parent] = $cache;
    }

    public static function clearCaches(): void
    {
        self::$childrenCache = null;
        self::$childPricesCache = null;
        self::$fromPriceCache = null;
        self::$variantPricesCache = null;
        self::$parentRulesCache = null;
        self::$processingParentIds = [];
    }

    private function isChildOfParent(int $parentId, int $childId): bool
    {
        $parentIds = Mage::getResourceSingleton('catalog/product_type_configurable')->getParentIdsByChild($childId);
        return in_array($parentId, array_map(intval(...), $parentIds), true);
    }

    private function getValidatedOptionProduct(
        Mage_Catalog_Model_Product $parent,
        int $childId,
        Mage_Sales_Model_Quote_Item_Option $option,
        bool $requireStorefrontEligibility,
    ): ?Mage_Catalog_Model_Product {
        $child = $option->getProduct();
        if (!$child instanceof Mage_Catalog_Model_Product || (int) $child->getId() !== $childId) {
            return null;
        }
        if ($child->getData(self::OPTION_VALIDATION_DATA) !== $this->optionValidationKey($parent, $requireStorefrontEligibility)) {
            return null;
        }
        return $this->prepareChild($parent, $child);
    }

    private function optionValidationKey(
        Mage_Catalog_Model_Product $parent,
        bool $requireStorefrontEligibility,
    ): string {
        return (int) $parent->getId()
            . '|' . (int) $parent->getStoreId()
            . '|' . ($requireStorefrontEligibility ? '1' : '0');
    }
}
