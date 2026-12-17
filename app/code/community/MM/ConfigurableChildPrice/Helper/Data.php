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

        $attribute = Mage::getSingleton('eav/config')->getAttribute(
            Mage_Catalog_Model_Product::ENTITY,
            self::ATTRIBUTE_CODE,
        );
        if (!$attribute || !$attribute->getId() || !$attribute->getBackend()) {
            return self::MODE_DEFAULT;
        }
        $table = $attribute->getBackend()->getTable();
        if (!is_string($table) || $table === '') {
            return self::MODE_DEFAULT;
        }

        $connection = Mage::getSingleton('core/resource')->getConnection('core_read');
        if (!$connection instanceof Maho\Db\Adapter\AdapterInterface) {
            throw new \RuntimeException('Database connection not available: core_read');
        }

        $select = $connection->select()
            ->from($table, ['value'])
            ->where('entity_id = ?', $productId)
            ->where('attribute_id = ?', (int) $attribute->getId())
            ->where('store_id = 0')
            ->limit(1);

        return $this->normalizeMode($connection->fetchOne($select));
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

    private function normalizeMode(mixed $value): int
    {
        if ($value === null || $value === '') {
            return self::MODE_DEFAULT;
        }
        $mode = (int) $value;
        return in_array($mode, [self::MODE_DEFAULT, self::MODE_CHILD, self::MODE_PARENT], true)
            ? $mode
            : self::MODE_DEFAULT;
    }
}
