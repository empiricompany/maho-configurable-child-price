<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

/**
 * @phpstan-import-type SourceOption from Mage_Eav_Model_Entity_Attribute_Source_Interface
 */
class MM_ConfigurableChildPrice_Model_Source_Mode extends Mage_Eav_Model_Entity_Attribute_Source_Abstract
{
    /**
     * @return list<SourceOption>
     */
    #[\Override]
    public function getAllOptions(bool $withEmpty = true, bool $defaultValues = false): array
    {
        if (!$this->_options) {
            $helper = Mage::helper('configurablechildprice');
            $this->_options = [
                [
                    'value' => MM_ConfigurableChildPrice_Helper_Data::MODE_DEFAULT,
                    'label' => $helper->__('Use Global Setting'),
                ],
                [
                    'value' => MM_ConfigurableChildPrice_Helper_Data::MODE_CHILD,
                    'label' => $helper->__('Child Product Price'),
                ],
                [
                    'value' => MM_ConfigurableChildPrice_Helper_Data::MODE_PARENT,
                    'label' => $helper->__('Parent Price with Option Deltas'),
                ],
            ];
        }
        if (!$withEmpty) {
            return $this->_options;
        }
        return array_merge(
            [['value' => '', 'label' => '']],
            $this->_options,
        );
    }

    /**
     * @return list<SourceOption>
     */
    public function toOptionArray(): array
    {
        return $this->getAllOptions();
    }
}
