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
            if (!is_object($dto)) {
                return;
            }
            /** @var \stdClass $dto */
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

            $priceModel = $helper->getConfigurablePriceModel($product);
            $this->applyProductPrices($dto, $product, $priceModel);

            $variants = $dto->variants;
            $variantPrices = $variants !== [] ? $priceModel->getVariantPriceMap($product) : [];
            foreach ($variants as $index => $variant) {
                $childId = (int) ($variant['id'] ?? 0);
                if ($childId <= 0 || !isset($variantPrices[$childId])) {
                    continue;
                }
                $regular = (float) $variantPrices[$childId]['regular'];
                $final = isset($variant['finalPrice']) && is_numeric($variant['finalPrice'])
                    ? (float) $variant['finalPrice']
                    : (float) $variantPrices[$childId]['final'];
                $crossedOut = $priceModel->getVariantCrossedOutReferencePrice($product, $regular);
                $reference = $crossedOut !== null && $crossedOut > $final ? $crossedOut : null;
                $variants[$index]['price'] = $regular;
                $variants[$index]['referencePrice'] = $reference;
            }
            if ($variants !== []) {
                $dto->variants = $variants;
            }
        } catch (\Throwable $e) {
            Mage::logException($e);
        }
    }

    /**
     * @param \stdClass $dto
     */
    private function applyProductPrices(
        object $dto,
        Mage_Catalog_Model_Product $product,
        MM_ConfigurableChildPrice_Model_Product_Type_Configurable_Price $priceModel,
    ): void {
        $from = $priceModel->getFromPrice($product, 1.0);
        if ($from === null) {
            return;
        }
        $final = (float) $from['final'];
        $regular = (float) $from['regular'];
        $fromChild = $priceModel->getFromPriceChild($product, 1.0);
        $minimalPrice = $dto->minimalPrice ?? null;

        $dto->price = $regular;
        $dto->finalPrice = $final;
        // The core minimum also covers required custom options and tier prices; only fall back to
        // the child final price when the core did not provide a minimum.
        $dto->minimalPrice = $minimalPrice !== null ? (float) $minimalPrice : $final;
        $dto->tierPrices = [];
        if ($fromChild instanceof Mage_Catalog_Model_Product) {
            $dto->specialPrice = $fromChild->getSpecialPrice();
            $dto->specialFromDate = $this->dateOnly($fromChild->getSpecialFromDate());
            $dto->specialToDate = $this->dateOnly($fromChild->getSpecialToDate());
        } else {
            $dto->specialPrice = $final < $regular ? $final : null;
            $dto->specialFromDate = null;
            $dto->specialToDate = null;
        }

        $crossedOut = $priceModel->getCrossedOutReferencePrice(
            $product,
            (int) $product->getId(),
            $final,
            $regular,
        );
        $reference = $crossedOut !== null && $crossedOut > $final ? $crossedOut : null;
        $dto->referencePrice = $reference;
        $dto->discountPercent = $reference !== null && $reference > 0.0
            ? (int) round(($reference - $final) / $reference * 100)
            : null;
    }

    private function dateOnly(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        return substr($value, 0, 10);
    }
}
