<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

class MM_ConfigurableChildPrice_Model_Resource_Catalog_Rule extends MM_ConfigurableChildPrice_Model_Resource_Abstract
{
    /**
     * Return the active catalog rule steps for one parent product with their end dates.
     *
     * @return list<array{operator: string, amount: float, stop: bool, end_date: ?string}>
     */
    public function getRuleStepsForProduct(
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
                ['action_operator', 'action_amount', 'action_stop'],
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

        $steps = [];
        foreach ($adapter->fetchAll($select) as $row) {
            if (is_array($row)) {
                $steps[] = $this->normalizeRuleStep($row);
            }
        }
        return $steps;
    }

    /**
     * Return active catalog rule steps grouped by parent, website and customer group for the indexer.
     *
     * @return array<string, list<array{operator: string, amount: float, stop: bool, end_date: ?string}>>
     */
    public function getRuleStepsByScope(string $coaTable, string $websiteDateTable): array
    {
        $adapter = $this->_getReadAdapter();
        if (!$adapter) {
            return [];
        }
        /** @var Mage_Core_Model_Resource $coreResource */
        $coreResource = Mage::getSingleton('core/resource');
        $select = $adapter->select()
            ->distinct(true)
            ->from(
                ['rp' => $coreResource->getTableName('catalogrule/rule_product')],
                [
                    'product_id',
                    'website_id',
                    'customer_group_id',
                    'rule_product_id',
                    'action_operator',
                    'action_amount',
                    'action_stop',
                    'sort_order',
                ],
            )
            ->join(
                ['r' => $coreResource->getTableName('catalogrule/rule')],
                'r.rule_id = rp.rule_id',
                ['rule_to_date' => 'to_date'],
            )
            ->join(
                ['wd' => $websiteDateTable],
                'wd.website_id = rp.website_id',
                ['website_date'],
            )
            ->join(
                ['coa' => $coaTable],
                'coa.parent_id = rp.product_id AND coa.website_id = rp.website_id'
                    . ' AND coa.customer_group_id = rp.customer_group_id',
                [],
            )
            ->where('r.is_active = ?', 1)
            ->where('r.from_date IS NULL OR r.from_date <= wd.website_date')
            ->where('r.to_date IS NULL OR r.to_date >= wd.website_date')
            ->order(['rp.product_id', 'rp.website_id', 'rp.customer_group_id', 'rp.sort_order', 'rp.rule_product_id']);

        $stepsByScope = [];
        foreach ($adapter->fetchAll($select) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $scopeKey = (int) $row['product_id'] . '|' . (int) $row['website_id'] . '|' . (int) $row['customer_group_id'];
            $stepsByScope[$scopeKey][] = $this->normalizeRuleStep($row);
        }
        return $stepsByScope;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{operator: string, amount: float, stop: bool, end_date: ?string}
     */
    private function normalizeRuleStep(array $row): array
    {
        $toDate = isset($row['rule_to_date']) ? (string) $row['rule_to_date'] : '';
        $endDate = $toDate !== '' && !str_starts_with($toDate, '0000') ? substr($toDate, 0, 10) : null;
        return [
            'operator' => (string) ($row['action_operator'] ?? ''),
            'amount' => (float) ($row['action_amount'] ?? 0.0),
            'stop' => (bool) ($row['action_stop'] ?? false),
            'end_date' => $endDate,
        ];
    }
}
