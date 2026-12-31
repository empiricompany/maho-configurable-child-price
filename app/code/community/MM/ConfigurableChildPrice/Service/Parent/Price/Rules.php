<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

class MM_ConfigurableChildPrice_Service_Parent_Price_Rules
{
    /**
     * @param list<array{operator: string, amount: float, stop: bool, end_date?: ?string}> $rules
     * @return array{price: float, end_date: ?string}
     */
    public function applyRules(array $rules, float $basePrice): array
    {
        $effective = max(0.0, $basePrice);
        $endDate = null;
        foreach ($rules as $rule) {
            $next = max(0.0, (float) Mage::helper('catalogrule')->calcPriceRule(
                $rule['operator'],
                $rule['amount'],
                $effective,
            ));
            $ruleEndDate = $rule['end_date'] ?? null;
            if ($next < $effective - 0.00005 && $ruleEndDate !== null && $ruleEndDate !== '') {
                $endDate = $endDate === null ? $ruleEndDate : min($endDate, $ruleEndDate);
            }
            $effective = $next;
            if ($rule['stop']) {
                break;
            }
        }
        return ['price' => $effective, 'end_date' => $endDate];
    }
}
