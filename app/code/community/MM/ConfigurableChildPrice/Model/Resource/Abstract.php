<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

abstract class MM_ConfigurableChildPrice_Model_Resource_Abstract extends Mage_Core_Model_Resource_Abstract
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
}
