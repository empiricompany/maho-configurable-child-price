<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

class MM_ConfigurableChildPrice_Helper_Data extends Mage_Core_Helper_Abstract
{
    public const string XML_PATH_ENABLED = 'catalog/configurablechildprice/enabled';
    public const string ATTRIBUTE_CODE = 'configurable_child_price_mode';
    public const int MODE_DEFAULT = 0;
    public const int MODE_CHILD = 1;
    public const int MODE_PARENT = 2;

    /** @var array<int, int> */
    private array $productModeCache = [];

    public function isEnabled(?int $storeId = null): bool
    {
        return Mage::getStoreConfigFlag(self::XML_PATH_ENABLED, $storeId);
    }

    public function isChildPriceModeForProduct(
        Mage_Catalog_Model_Product $product,
        ?int $storeId = null,
    ): bool {
        $mode = $this->getProductMode($product);
        if ($mode === self::MODE_CHILD) {
            return true;
        }
        if ($mode === self::MODE_PARENT) {
            return false;
        }
        return $this->isEnabled($storeId ?? $product->getStoreId());
    }

    public function isChildPriceModeForProductId(int $productId, ?int $storeId = null): bool
    {
        $mode = $this->getProductModeById($productId);
        if ($mode === self::MODE_CHILD) {
            return true;
        }
        if ($mode === self::MODE_PARENT) {
            return false;
        }
        return $this->isEnabled($storeId);
    }

    public function getProductMode(Mage_Catalog_Model_Product $product): int
    {
        if ($product->hasData(self::ATTRIBUTE_CODE)) {
            return $this->normalizeMode($product->getData(self::ATTRIBUTE_CODE));
        }
        $productId = (int) $product->getId();
        if ($productId > 0) {
            return $this->getProductModeById($productId);
        }
        return self::MODE_DEFAULT;
    }

    public function getProductModeById(int $productId): int
    {
        if ($productId <= 0) {
            return self::MODE_DEFAULT;
        }
        if (array_key_exists($productId, $this->productModeCache)) {
            return $this->productModeCache[$productId];
        }

        /** @var Mage_Catalog_Model_Resource_Product $resource */
        $resource = Mage::getResourceSingleton('catalog/product');
        $value = $resource->getAttributeRawValue($productId, self::ATTRIBUTE_CODE, 0);
        if (is_array($value)) {
            $value = null;
        }

        return $this->productModeCache[$productId] = $this->normalizeMode(
            is_scalar($value) || $value === null ? $value : null,
        );
    }

    public function clearProductModeCache(?int $productId = null): void
    {
        if ($productId === null) {
            $this->productModeCache = [];
            return;
        }
        unset($this->productModeCache[$productId]);
    }

    /**
     * Load the mode of several products with one query, caching absent rows as the default mode.
     *
     * @param list<int> $productIds
     */
    public function preloadProductModes(array $productIds): void
    {
        $ids = [];
        foreach ($productIds as $productId) {
            $id = (int) $productId;
            if ($id > 0 && !array_key_exists($id, $this->productModeCache)) {
                $ids[$id] = $id;
            }
        }
        if ($ids === []) {
            return;
        }

        $attribute = Mage::getSingleton('eav/config')->getAttribute(
            Mage_Catalog_Model_Product::ENTITY,
            self::ATTRIBUTE_CODE,
        );
        if ($attribute === false || !$attribute->getId()) {
            return;
        }
        $table = $attribute->getBackend()->getTable();
        if (!is_string($table) || $table === '') {
            return;
        }

        $adapter = $this->getConnection('core_read');
        $select = $adapter->select()
            ->from($table, ['entity_id', 'value'])
            ->where('attribute_id = ?', (int) $attribute->getId())
            ->where('store_id = ?', 0)
            ->where('entity_id IN (?)', array_values($ids));
        $values = [];
        foreach ($adapter->fetchAll($select) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $values[(int) $row['entity_id']] = $row['value'] ?? null;
        }
        foreach ($ids as $id) {
            $value = $values[$id] ?? null;
            $this->productModeCache[$id] = $this->normalizeMode(is_scalar($value) || $value === null ? $value : null);
        }
    }

    public function getWriteConnection(): Maho\Db\Adapter\AdapterInterface
    {
        return $this->getConnection('core_write');
    }

    private function getConnection(string $type): Maho\Db\Adapter\AdapterInterface
    {
        $connection = Mage::getSingleton('core/resource')->getConnection($type);
        if (!$connection instanceof Maho\Db\Adapter\AdapterInterface) {
            throw new \RuntimeException('Database connection not available: ' . $type);
        }
        return $connection;
    }

    /**
     * Resolve the configurable price model, which this module rewrites.
     */
    public function getConfigurablePriceModel(
        Mage_Catalog_Model_Product $product,
    ): MM_ConfigurableChildPrice_Model_Product_Type_Configurable_Price {
        $priceModel = $product->getPriceModel();
        if ($priceModel instanceof MM_ConfigurableChildPrice_Model_Product_Type_Configurable_Price) {
            return $priceModel;
        }

        $priceModel = Mage::getModel('catalog/product_type_configurable_price');
        if (!$priceModel instanceof MM_ConfigurableChildPrice_Model_Product_Type_Configurable_Price) {
            throw new \RuntimeException('The configurable price model rewrite is not active.');
        }
        return $priceModel;
    }

    private function normalizeMode(int|float|string|bool|null $value): int
    {
        if ($value === null || $value === '' || $value === false) {
            return self::MODE_DEFAULT;
        }
        $mode = (int) $value;
        return in_array($mode, [self::MODE_DEFAULT, self::MODE_CHILD, self::MODE_PARENT], true)
            ? $mode
            : self::MODE_DEFAULT;
    }
}
