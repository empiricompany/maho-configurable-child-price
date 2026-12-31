<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

class MM_ConfigurableChildPrice_Model_Resource_Product_Mode extends Mage_Core_Model_Resource_Abstract
{
    #[\Override]
    protected function _construct(): void {}

    #[\Override]
    protected function _getReadAdapter(): false|Maho\Db\Adapter\AdapterInterface
    {
        return Mage::getSingleton('core/resource')->getConnection('core_read');
    }

    #[\Override]
    protected function _getWriteAdapter(): false|Maho\Db\Adapter\AdapterInterface
    {
        return Mage::getSingleton('core/resource')->getConnection('core_write');
    }

    /**
     * @param list<int> $productIds
     * @return array<int, int|string|null>
     */
    public function getModeValues(string $attributeCode, array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }
        $attribute = Mage::getSingleton('eav/config')->getAttribute(
            Mage_Catalog_Model_Product::ENTITY,
            $attributeCode,
        );
        if (!$attribute instanceof Mage_Eav_Model_Entity_Attribute_Abstract || !$attribute->getId()) {
            return [];
        }
        $table = $attribute->getBackend()->getTable();
        if (!is_string($table) || $table === '') {
            return [];
        }
        $adapter = $this->_getReadAdapter();
        if (!$adapter) {
            return [];
        }

        $select = $adapter->select()
            ->from($table, ['entity_id', 'value'])
            ->where('attribute_id = ?', (int) $attribute->getId())
            ->where('store_id = ?', 0)
            ->where('entity_id IN (?)', $productIds);

        $values = [];
        foreach ($adapter->fetchAll($select) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $productId = (int) ($row['entity_id'] ?? 0);
            if ($productId <= 0) {
                continue;
            }
            $value = $row['value'] ?? null;
            if (is_int($value) || is_string($value)) {
                $values[$productId] = $value;
            } elseif (is_float($value)) {
                $values[$productId] = (int) $value;
            } else {
                $values[$productId] = null;
            }
        }
        return $values;
    }
}
