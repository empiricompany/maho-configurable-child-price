<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

class MM_ConfigurableChildPrice_Model_ParentPriceMirror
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
            $this->reindexProductLabels($changed);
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
            if ($storeId <= 0 || !$helper->isChildPriceModeForProductId($parentId, $storeId)) {
                continue;
            }

            $values = $this->calculateValuesForStore($parentId, $storeId);
            $primaryValues ??= $values;
            if ($this->writeValues($parentId, $storeId, $values)) {
                $changed = true;
            }
        }

        if ($primaryValues !== null && $this->writeValues($parentId, 0, $primaryValues)) {
            $changed = true;
        }

        return $changed;
    }

    /**
     * @return array{price: float, special_price: ?float, special_from_date: null, special_to_date: null}
     */
    private function calculateValuesForStore(int $parentId, int $storeId): array
    {
        $parent = Mage::getModel('catalog/product')->setStoreId($storeId)->load($parentId);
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
    private function writeValues(int $parentId, int $storeId, array $values): bool
    {
        $product = Mage::getModel('catalog/product')->setStoreId($storeId)->load($parentId);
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
        $attribute = Mage::getSingleton('eav/config')->getAttribute(
            Mage_Catalog_Model_Product::ENTITY,
            MM_ConfigurableChildPrice_Helper_Data::ATTRIBUTE_CODE,
        );
        if (!$attribute || !$attribute->getId() || !$attribute->getBackend()) {
            return [];
        }
        $table = $attribute->getBackend()->getTable();
        if (!is_string($table) || $table === '') {
            return [];
        }

        $connection = Mage::getSingleton('core/resource')->getConnection('core_read');
        if (!$connection instanceof Maho\Db\Adapter\AdapterInterface) {
            throw new \RuntimeException('Database connection not available: core_read');
        }

        $select = $connection->select()
            ->from(
                ['e' => Mage::getSingleton('core/resource')->getTableName('catalog/product')],
                ['entity_id'],
            )
            ->joinLeft(
                ['m' => $table],
                'm.entity_id = e.entity_id AND m.attribute_id = ' . (int) $attribute->getId() . ' AND m.store_id = 0',
                [],
            )
            ->where('e.type_id = ?', Mage_Catalog_Model_Product_Type::TYPE_CONFIGURABLE)
            ->order('e.entity_id ASC');

        /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
        $helper = Mage::helper('configurablechildprice');
        if ($helper->isEnabled()) {
            $select->where(
                '(m.value IS NULL OR m.value <> ?)',
                MM_ConfigurableChildPrice_Helper_Data::MODE_PARENT,
            );
        } else {
            $select->where('m.value = ?', MM_ConfigurableChildPrice_Helper_Data::MODE_CHILD);
        }

        return array_map(intval(...), $connection->fetchCol($select));
    }

    /**
     * @param list<int> $parentIds
     */
    private function reindexProductLabels(array $parentIds): void
    {
        $class = 'MM_ProductLabels_Model_Indexer';
        if (!class_exists($class)
            || !Mage::helper('core')->isModuleEnabled('MM_ProductLabels')
            || !Mage::getStoreConfigFlag('productlabels/general/enabled')
        ) {
            return;
        }

        try {
            $indexer = new $class();
            if (is_callable([$indexer, 'reindexList'])) {
                call_user_func([$indexer, 'reindexList'], $parentIds);
            }
        } catch (\Throwable $e) {
            Mage::logException($e);
        }
    }
}
