<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

class MM_ConfigurableChildPrice_Service_Parent_Price_Mirror
{
    /**
     * @param list<int> $parentIds
     * @return list<int> changed parent ids
     */
    public function syncParents(array $parentIds): array
    {
        $ids = [];
        foreach ($parentIds as $parentId) {
            $id = (int) $parentId;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if ($ids === []) {
            return [];
        }

        $changed = [];
        foreach ($ids as $parentId) {
            if ($this->syncParent($parentId)) {
                $changed[] = $parentId;
            }
        }

        if ($changed !== []) {
            foreach ($changed as $parentId) {
                Mage::getModel('catalog/product')->setId($parentId)->cleanModelCache();
            }
            Mage::dispatchEvent('configurablechildprice_parent_prices_synced', ['parent_ids' => $changed]);
        }

        return $changed;
    }

    /**
     * @return list<int> changed parent ids
     */
    public function syncAll(): array
    {
        return $this->syncParents($this->getChildModeParentIds());
    }

    private function syncParent(int $parentId): bool
    {
        $product = Mage::getModel('catalog/product')->setStoreId(0)->load($parentId);
        if (!$product->getId() || $product->getTypeId() !== Mage_Catalog_Model_Product_Type::TYPE_CONFIGURABLE) {
            return false;
        }

        $websiteIds = array_values(array_filter(array_map(intval(...), $product->getWebsiteIds())));
        if ($websiteIds === []) {
            return false;
        }

        $defaultWebsite = Mage::app()->getWebsite(true);
        $defaultWebsiteId = $defaultWebsite instanceof Mage_Core_Model_Website ? (int) $defaultWebsite->getId() : 0;
        if ($defaultWebsiteId > 0 && in_array($defaultWebsiteId, $websiteIds, true)) {
            $websiteIds = array_values(array_unique(array_merge([$defaultWebsiteId], $websiteIds)));
        }

        /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
        $helper = Mage::helper('configurablechildprice');
        if (!$helper->isChildPriceModeForProduct($product)) {
            return false;
        }
        $changed = false;
        $primaryValues = null;

        foreach ($websiteIds as $websiteId) {
            $website = Mage::app()->getWebsite($websiteId);
            if (!$website instanceof Mage_Core_Model_Website) {
                continue;
            }
            $store = $website->getDefaultStore();
            if (!$store instanceof Mage_Core_Model_Store) {
                continue;
            }
            $storeId = (int) $store->getId();
            if ($storeId <= 0) {
                continue;
            }

            $storeProduct = $this->loadProduct($parentId, $storeId);
            if (!$storeProduct->getId()) {
                continue;
            }
            $values = $this->calculateValues($storeProduct);
            $primaryValues ??= $values;
            if ($this->writeValues($storeProduct, $parentId, $storeId, $values)) {
                $changed = true;
            }
        }

        if ($primaryValues !== null && $this->writeValues($product, $parentId, 0, $primaryValues)) {
            $changed = true;
        }

        return $changed;
    }

    private function loadProduct(int $parentId, int $storeId): Mage_Catalog_Model_Product
    {
        return Mage::getModel('catalog/product')->setStoreId($storeId)->load($parentId);
    }

    /**
     * @return array{price: float, special_price: ?float, special_from_date: null, special_to_date: null}
     */
    private function calculateValues(Mage_Catalog_Model_Product $parent): array
    {
        $parent->setCustomerGroupId(Mage_Customer_Model_Group::NOT_LOGGED_IN_ID);

        /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
        $helper = Mage::helper('configurablechildprice');
        $from = $helper->getConfigurablePriceModel($parent)->getFromPrice($parent);
        if ($from === null) {
            return [
                'price' => 0.0,
                'special_price' => null,
                'special_from_date' => null,
                'special_to_date' => null,
            ];
        }

        $price = (float) $from['regular'];
        $final = (float) $from['final'];

        return [
            'price' => $price,
            'special_price' => round($final, 4) < round($price, 4) ? $final : null,
            'special_from_date' => null,
            'special_to_date' => null,
        ];
    }

    /**
     * @param array{price: float, special_price: ?float, special_from_date: null, special_to_date: null} $values
     */
    private function writeValues(
        Mage_Catalog_Model_Product $product,
        int $parentId,
        int $storeId,
        array $values,
    ): bool {
        if (!$product->getId() || !$this->valuesChanged($product, $values)) {
            return false;
        }

        $resource = Mage::getResourceSingleton('catalog/product_action');
        if (!$resource instanceof Mage_Catalog_Model_Resource_Product_Action) {
            throw new \RuntimeException('The catalog product action resource is not available.');
        }

        $resource->updateAttributes([$parentId], [
            'price' => $values['price'],
            'special_price' => $values['special_price'],
            'special_from_date' => null,
            'special_to_date' => null,
        ], $storeId);

        return true;
    }

    /**
     * @param array{price: float, special_price: ?float, special_from_date: null, special_to_date: null} $values
     */
    private function valuesChanged(Mage_Catalog_Model_Product $product, array $values): bool
    {
        $currentPrice = $product->getData('price');
        if ($currentPrice === null || $currentPrice === '' || abs((float) $currentPrice - $values['price']) > 0.00005) {
            return true;
        }

        $currentSpecial = $product->getData('special_price');
        if ($values['special_price'] === null) {
            if ($currentSpecial !== null && $currentSpecial !== '') {
                return true;
            }
        } elseif ($currentSpecial === null
            || $currentSpecial === ''
            || abs((float) $currentSpecial - $values['special_price']) > 0.00005
        ) {
            return true;
        }

        foreach (['special_from_date', 'special_to_date'] as $dateCode) {
            $value = $product->getData($dateCode);
            if ($value !== null && $value !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<int>
     */
    private function getChildModeParentIds(): array
    {
        $collection = Mage::getResourceModel('catalog/product_collection')
            ->setStoreId(0)
            ->addAttributeToSelect([MM_ConfigurableChildPrice_Helper_Data::ATTRIBUTE_CODE])
            ->addAttributeToFilter('type_id', Mage_Catalog_Model_Product_Type::TYPE_CONFIGURABLE);

        /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
        $helper = Mage::helper('configurablechildprice');
        $ids = [];
        foreach ($collection as $product) {
            if (!$product instanceof Mage_Catalog_Model_Product) {
                continue;
            }
            if ($helper->isChildPriceModeForProduct($product)) {
                $ids[] = (int) $product->getId();
            }
        }
        return $ids;
    }
}
