<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

class MM_ConfigurableChildPrice_Block_Adminhtml_Product_Price_Lock extends Mage_Core_Block_Template
{
    public function isGlobalEnabled(): bool
    {
        /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
        $helper = Mage::helper('configurablechildprice');
        return $helper->isEnabled();
    }

    public function getJsonConfig(): string
    {
        return (string) Mage::helper('core')->jsonEncode([
            'globalEnabled' => $this->isGlobalEnabled(),
        ]);
    }
}
