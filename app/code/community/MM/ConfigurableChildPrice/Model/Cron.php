<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

final class MM_ConfigurableChildPrice_Model_Cron
{
    #[Maho\Config\CronJob('configurablechildprice_sync_parent_prices', schedule: '0 * * * *')]
    public function syncParentPrices(): void
    {
        try {
            (new MM_ConfigurableChildPrice_Model_ParentPriceMirror())->syncAll();
        } catch (\Throwable $e) {
            Mage::logException($e);
        }
    }
}
