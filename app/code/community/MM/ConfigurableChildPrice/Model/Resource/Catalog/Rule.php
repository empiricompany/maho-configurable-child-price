<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

class MM_ConfigurableChildPrice_Model_Resource_Catalog_Rule extends Mage_Core_Model_Resource_Abstract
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
     * Return active catalog rule steps for a product with the rule end date in the same row.
     *
     * @return list<array<string, mixed>>
     */
    public function getRulesForProduct(
        int $timestamp,
        int $websiteId,
        int $customerGroupId,
        int $productId,
    ): array {
        $adapter = $this->_getReadAdapter();
        if (!$adapter) {
            return [];
        }
        /** @var Mage_Core_Model_Resource $coreResource */
        $coreResource = Mage::getSingleton('core/resource');
        $select = $adapter->select()
            ->from(
                ['rp' => $coreResource->getTableName('catalogrule/rule_product')],
                ['rule_id', 'action_operator', 'action_amount', 'action_stop', 'sort_order'],
            )
            ->join(
                ['r' => $coreResource->getTableName('catalogrule/rule')],
                'r.rule_id = rp.rule_id',
                ['rule_to_date' => 'to_date'],
            )
            ->where('rp.website_id = ?', $websiteId)
            ->where('rp.customer_group_id = ?', $customerGroupId)
            ->where('rp.product_id = ?', $productId)
            ->where('rp.from_time = 0 OR rp.from_time <= ?', $timestamp)
            ->where('rp.to_time = 0 OR rp.to_time >= ?', $timestamp)
            ->where('r.is_active = ?', 1)
            ->order(['rp.sort_order ASC', 'rp.rule_product_id ASC']);

        $rows = $adapter->fetchAll($select);
        $result = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $result[] = $row;
            }
        }
        return $result;
    }
}
