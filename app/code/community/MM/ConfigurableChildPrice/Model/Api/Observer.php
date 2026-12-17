<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

class MM_ConfigurableChildPrice_Model_Api_Observer
{
    #[Maho\Config\Observer('api_product_dto_build', area: 'api')]
    public function applyChildVariantPrices(Maho\Event\Observer $observer): void
    {
        try {
            $event = $observer->getEvent();
            if ($event === null) {
                return;
            }
            $product = $event->getProduct();
            if (!$product instanceof Mage_Catalog_Model_Product
                || $product->getTypeId() !== Mage_Catalog_Model_Product_Type::TYPE_CONFIGURABLE
            ) {
                return;
            }
            $dto = $event->getDto();
            if (!is_object($dto) || !isset($dto->variants) || !is_array($dto->variants) || $dto->variants === []) {
                return;
            }

            /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
            $helper = Mage::helper('configurablechildprice');
            if (!$helper->isChildPriceModeForProduct($product)) {
                return;
            }

            $customerGroupId = $event->getCustomerGroupId();
            if ($customerGroupId !== null) {
                $product = clone $product;
                $product->setCustomerGroupId((int) $customerGroupId);
            }

            $variantPrices = $helper->getConfigurablePriceModel($product)->getVariantPriceMap($product);
            if ($variantPrices === []) {
                return;
            }

            foreach ($dto->variants as $index => $variant) {
                if (!is_array($variant)) {
                    continue;
                }
                $childId = (int) ($variant['id'] ?? 0);
                if ($childId <= 0 || !isset($variantPrices[$childId])) {
                    continue;
                }
                $dto->variants[$index]['price'] = (float) $variantPrices[$childId]['regular'];
            }
        } catch (\Throwable $e) {
            Mage::logException($e);
        }
    }
}
