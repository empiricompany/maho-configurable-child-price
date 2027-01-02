<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

class MM_ConfigurableChildPrice_Block_Product_View_Type_Configurable extends Mage_Catalog_Block_Product_View_Type_Configurable
{
    #[\Override]
    public function getJsonConfig(): string
    {
        $json = parent::getJsonConfig();
        $product = $this->getProduct();
        if (!$product instanceof Mage_Catalog_Model_Product
            || $product->getTypeId() !== Mage_Catalog_Model_Product_Type::TYPE_CONFIGURABLE
        ) {
            return $json;
        }

        /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
        $helper = Mage::helper('configurablechildprice');
        if (!$helper->isChildPriceModeForProduct($product)) {
            return $json;
        }
        /** @var Mage_Catalog_Helper_Data $catalogHelper */
        $catalogHelper = Mage::helper('catalog');
        if ($catalogHelper->canApplyMsrp($product)) {
            $config = Mage::helper('core')->jsonDecode($json);
            if (!is_array($config)) {
                return $json;
            }
            $config = $this->zeroAttributeOptionPrices($config);
            $priceModel = $helper->getConfigurablePriceModel($product);
            $qtyIncrements = $this->getMapChildQtyIncrements($product, $priceModel);
            if ($qtyIncrements !== []) {
                $config['childQtyIncrements'] = $qtyIncrements;
                $config['labels'] = $this->getPriceBoxLabels();
            }
            return Mage::helper('core')->jsonEncode($config);
        }

        $config = Mage::helper('core')->jsonDecode($json);
        if (!is_array($config)) {
            return $json;
        }

        $priceModel = $helper->getConfigurablePriceModel($product);
        $childPriceMap = $priceModel->getChildPrices($product);
        $priceChildrenById = [];
        foreach ($priceModel->getChildren($product) as $priceChild) {
            $priceChildrenById[(int) $priceChild->getId()] = $priceChild;
        }
        $childPrices = [];
        foreach ($this->getAllowProducts() as $child) {
            if (!$child instanceof Mage_Catalog_Model_Product || !$priceModel->isChildAvailable($child)) {
                continue;
            }
            $childId = (int) $child->getId();
            if (!isset($childPriceMap[$childId])) {
                continue;
            }
            $tierChild = $priceChildrenById[$childId] ?? $child;
            $displayPrices = $this->getVariantDisplayPrices(
                $product,
                $childPriceMap[$childId]['final'],
                $childPriceMap[$childId]['regular'],
            );
            $entry = [
                'price' => $displayPrices['price'],
                'oldPrice' => $displayPrices['oldPrice'],
                'percentBase' => $displayPrices['percentBase'],
            ];
            $priceHtml = $this->getChildPriceHtml($child, $product, $childPriceMap[$childId]);
            if ($priceHtml !== '') {
                $entry['priceHtml'] = $priceHtml;
            }
            if ($this->hasChildTierPrices($tierChild)) {
                $tierHtml = $this->getChildTierPriceHtml($tierChild, $product, $childPriceMap[$childId]);
                if ($tierHtml !== '') {
                    $entry['tierHtml'] = $tierHtml;
                    $tierData = $this->getChildTierPriceDeltas($tierChild, $product, $childPriceMap[$childId]);
                    $entry['tierPrices'] = $tierData['tierPrices'];
                    $entry['tierPricesInclTax'] = $tierData['tierPricesInclTax'];
                }
            }
            $qtyIncrements = $this->getChildQtyIncrements($tierChild);
            if ($qtyIncrements !== null) {
                $entry['qtyIncrements'] = $qtyIncrements;
            }
            $childPrices[$childId] = $entry;
        }

        $from = $priceModel->getFromPrice($product);
        if ($from !== null) {
            $fromDisplayPrices = $this->getDisplayPrices(
                $product,
                $product,
                $from['final'],
                $from['regular'],
            );
        } else {
            $fromDisplayPrices = ['price' => 0.0, 'oldPrice' => 0.0, 'percentBase' => 0.0];
        }
        $fromPrice = [
            'price' => $fromDisplayPrices['price'],
            'oldPrice' => $fromDisplayPrices['oldPrice'],
            'percentBase' => $fromDisplayPrices['percentBase'],
        ];
        $fromPriceHtml = $this->getFromPriceHtml($product, $from);
        if ($fromPriceHtml !== '') {
            $fromPrice['priceHtml'] = $fromPriceHtml;
        }

        $config['childPrices'] = $childPrices;
        $config['fromPrice'] = $fromPrice;
        $config['basePrice'] = $fromPrice['price'];
        $config['oldPrice'] = $fromPrice['oldPrice'];
        $config['labels'] = $this->getPriceBoxLabels();
        if (isset($config['taxConfig']) && is_array($config['taxConfig'])) {
            $config['taxConfig']['pricePrecision'] = (int) Mage::app()
                ->getStore($product->getStoreId())
                ->getPricePrecision();
            $config['taxConfig']['appliedRates'] = $this->getAppliedTaxRates($product);
        }
        if (isset($config['variantOldPrices']) && is_array($config['variantOldPrices'])) {
            foreach ($childPrices as $childId => $entry) {
                $config['variantOldPrices'][$childId] = $entry['oldPrice'] > $entry['price']
                    ? $entry['oldPrice']
                    : null;
            }
        }

        return Mage::helper('core')->jsonEncode($this->zeroAttributeOptionPrices($config));
    }

    /**
     * Quantity increment metadata per child for MAP requests. It carries no prices or price HTML.
     *
     * @return array<int, float>
     */
    protected function getMapChildQtyIncrements(
        Mage_Catalog_Model_Product $parent,
        MM_ConfigurableChildPrice_Model_Product_Type_Configurable_Price $priceModel,
    ): array {
        $increments = [];
        foreach ($this->getAllowProducts() as $child) {
            if (!$child instanceof Mage_Catalog_Model_Product || !$priceModel->isChildAvailable($child)) {
                continue;
            }
            $childIncrements = $this->getChildQtyIncrements($child);
            if ($childIncrements !== null) {
                $increments[(string) (int) $child->getId()] = $childIncrements;
            }
        }
        return $increments;
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    protected function zeroAttributeOptionPrices(array $config): array
    {
        if (!isset($config['attributes']) || !is_array($config['attributes'])) {
            return $config;
        }
        foreach ($config['attributes'] as &$attribute) {
            if (!is_array($attribute) || !isset($attribute['options']) || !is_array($attribute['options'])) {
                continue;
            }
            foreach ($attribute['options'] as &$option) {
                if (!is_array($option)) {
                    continue;
                }
                $option['price'] = 0;
                $option['oldPrice'] = 0;
            }
            unset($option);
        }
        unset($attribute);
        return $config;
    }

    /**
     * Tax rates applied to the product, used by the JS percent option recalculation to round each tax
     * independently like Mage_Tax_Helper_Data::_calculatePriceInclTaxWithMultipleRates().
     *
     * @return list<array{percent: float}>
     */
    protected function getAppliedTaxRates(Mage_Catalog_Model_Product $product): array
    {
        try {
            $taxCalculation = Mage::getSingleton('tax/calculation');
            if (!$taxCalculation->getCustomer() && Mage::registry('current_customer')) {
                $taxCalculation->setCustomer(Mage::registry('current_customer'));
            }
            $request = $taxCalculation->getRateRequest();
            $request->setProductClassId($product->getTaxClassId());
            $rates = [];
            foreach ($taxCalculation->getAppliedRates($request) as $rate) {
                $rates[] = ['percent' => (float) ($rate['percent'] ?? 0.0)];
            }
            return $rates;
        } catch (\Throwable $e) {
            Mage::logException($e);
            return [];
        }
    }

    protected function convertPrice(Mage_Catalog_Model_Product $product, float $price): float
    {
        $store = Mage::app()->getStore($product->getStoreId());
        return (float) $store->convertPrice($price);
    }

    protected function roundConvertedPrice(Mage_Catalog_Model_Product $product, float $price): float
    {
        return Mage::app()->getStore($product->getStoreId())->roundPrice($this->convertPrice($product, $price));
    }

    /**
     * Price and old price sent to the client. When Maho_PriceHistory applies, the old price is the crossed-out
     * price of the history; when the store announces no reduction, the old price equals the price so the price
     * box stays empty of old price and badge. percentBase is the unrounded converted final price used to
     * calculate percent custom options in the same order as the core: percentage first, then conversion.
     *
     * @return array{price: float, oldPrice: float, percentBase: float}
     */
    protected function getDisplayPrices(
        Mage_Catalog_Model_Product $parent,
        Mage_Catalog_Model_Product $source,
        float $final,
        float $regular,
    ): array {
        $price = $this->roundConvertedPrice($parent, $final);
        $percentBase = $this->convertPrice($parent, $final);
        if (!$source->hasData('crossed_out_price')) {
            return [
                'price' => $price,
                'oldPrice' => $this->roundConvertedPrice($parent, $regular),
                'percentBase' => $percentBase,
            ];
        }
        $crossedOut = $source->getData('crossed_out_price');
        $crossedOutFinal = $source->getData('crossed_out_final_price');
        if ($crossedOut === null
            || ($crossedOutFinal !== null && abs((float) $crossedOutFinal - $final) >= 0.005)
        ) {
            return ['price' => $price, 'oldPrice' => $price, 'percentBase' => $percentBase];
        }
        $oldPrice = $this->roundConvertedPrice($parent, (float) $crossedOut);
        return [
            'price' => $price,
            'oldPrice' => $oldPrice > $price ? $oldPrice : $price,
            'percentBase' => $percentBase,
        ];
    }

    /**
     * Variant price and old price sent to the client. Under Price History override the child reference
     * is not announced for configurable variants, so the old price equals the price.
     *
     * @return array{price: float, oldPrice: float, percentBase: float}
     */
    protected function getVariantDisplayPrices(
        Mage_Catalog_Model_Product $parent,
        float $final,
        float $regular,
    ): array {
        $price = $this->roundConvertedPrice($parent, $final);
        $percentBase = $this->convertPrice($parent, $final);
        /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
        $helper = Mage::helper('configurablechildprice');
        if ($helper->getConfigurablePriceModel($parent)->isPriceHistoryOverrideActive($parent)) {
            return ['price' => $price, 'oldPrice' => $price, 'percentBase' => $percentBase];
        }
        return [
            'price' => $price,
            'oldPrice' => $this->roundConvertedPrice($parent, $regular),
            'percentBase' => $percentBase,
        ];
    }

    protected function prepareVariantPriceHistory(
        Mage_Catalog_Model_Product $render,
        Mage_Catalog_Model_Product $parent,
        float $final,
    ): void {
        /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
        $helper = Mage::helper('configurablechildprice');
        if ($helper->getConfigurablePriceModel($parent)->isPriceHistoryOverrideActive($parent)) {
            $render->setData('crossed_out_price', null);
            $render->setData('crossed_out_final_price', $final);
            $render->setData('crossed_out_price_period_days', null);
            return;
        }
        $render->unsetData('crossed_out_price');
        $render->unsetData('crossed_out_final_price');
        $render->unsetData('crossed_out_price_period_days');
    }

    /**
     * @param array{final: float, regular: float, raw_final: float} $childPrice
     */
    protected function getChildPriceHtml(
        Mage_Catalog_Model_Product $child,
        Mage_Catalog_Model_Product $parent,
        array $childPrice,
    ): string {
        $render = clone $child;
        $render->setStoreId((int) $parent->getStoreId());
        if ($parent->getCustomerGroupId() !== null) {
            $render->setCustomerGroupId($parent->getCustomerGroupId());
        }
        $render->setData('entity_id', $parent->getId());
        $render->setData('tax_class_id', $parent->getData('tax_class_id'));
        // Like core configurable products, the price-history notice below a variant price shows no amount
        // because the options change the crossed-out price.
        $render->setHasOptions(true);
        $render->setData('price', (float) $childPrice['regular']);
        $render->setFinalPrice((float) $childPrice['final']);
        $render->setData('minimal_price', null);
        $render->setData('tier_price', []);
        $render->setData('group_price', []);
        $this->prepareVariantPriceHistory($render, $parent, (float) $childPrice['final']);
        return $this->renderPriceBoxHtml($render);
    }

    /**
     * @param array{final: float, regular: float, raw_final: float}|null $from
     */
    protected function getFromPriceHtml(Mage_Catalog_Model_Product $parent, ?array $from): string
    {
        if ($from === null) {
            return '';
        }
        $render = clone $parent;
        $render->setData('price', (float) $from['regular']);
        $render->setFinalPrice((float) $from['final']);
        $render->setData('minimal_price', null);
        $render->setData('tier_price', []);
        $render->setData('group_price', []);
        return $this->renderPriceBoxHtml($render);
    }

    protected function renderPriceBoxHtml(Mage_Catalog_Model_Product $product): string
    {
        $layout = $this->getLayout();
        if (!$layout) {
            return '';
        }
        $block = $layout->createBlock('catalog/product_price');
        if (!$block instanceof Mage_Catalog_Block_Product_Price) {
            return '';
        }
        $block->setTemplate('catalog/product/price.phtml')
            ->setProduct($product)
            ->setData('display_minimal_price', false);
        return trim((string) $block->toHtml());
    }

    protected function hasChildTierPrices(Mage_Catalog_Model_Product $child): bool
    {
        if (!is_array($child->getData('tier_price'))) {
            $attribute = $child->getResource()->getAttribute('tier_price');
            if ($attribute instanceof Mage_Eav_Model_Entity_Attribute_Abstract) {
                $attribute->getBackend()->afterLoad($child);
            }
        }
        $tierPrices = $child->getData('tier_price');
        return is_array($tierPrices) && $tierPrices !== [];
    }

    /**
     * @param array{final: float, regular: float, raw_final: float} $childPrice
     */
    protected function getChildTierPriceHtml(
        Mage_Catalog_Model_Product $child,
        Mage_Catalog_Model_Product $parent,
        array $childPrice,
    ): string {
        $layout = $this->getLayout();
        if (!$layout) {
            return '';
        }
        $viewBlock = $layout->getBlock('product.info');
        $template = $viewBlock instanceof Mage_Catalog_Block_Product_Abstract
            ? $viewBlock->getTierPriceTemplate()
            : 'catalog/product/view/tierprices.phtml';

        $renderChild = $this->createChildRenderProduct($child, $parent, $childPrice);

        $block = $layout->createBlock('configurablechildprice/catalog_product_price')
            ->setTemplate($template)
            ->setProduct($renderChild)
            ->setInGrouped($renderChild->isGrouped())
            ->setParent($parent);
        return trim((string) $block->toHtml());
    }

    /**
     * Price deltas for the selected child, relative to its final price. Product.OptionsPrice adds them
     * to the displayed price (which includes custom options) when refreshing the tier price table.
     *
     * @param array{final: float, regular: float, raw_final: float} $childPrice
     * @return array{tierPrices: list<float>, tierPricesInclTax: list<float>}
     */
    protected function getChildTierPriceDeltas(
        Mage_Catalog_Model_Product $child,
        Mage_Catalog_Model_Product $parent,
        array $childPrice,
    ): array {
        $renderChild = $this->createChildRenderProduct($child, $parent, $childPrice);
        /** @var Mage_Catalog_Helper_Product_Type_Composite $compositeHelper */
        $compositeHelper = Mage::helper('catalog/product_type_composite');
        $jsonConfig = $compositeHelper->prepareJsonProductConfig($renderChild);
        return [
            'tierPrices' => array_values(array_map(
                static fn(mixed $value): float => (float) $value,
                $jsonConfig['tierPrices'],
            )),
            'tierPricesInclTax' => array_values(array_map(
                static fn(mixed $value): float => (float) $value,
                $jsonConfig['tierPricesInclTax'],
            )),
        ];
    }

    /**
     * @param array{final: float, regular: float, raw_final: float} $childPrice
     */
    protected function createChildRenderProduct(
        Mage_Catalog_Model_Product $child,
        Mage_Catalog_Model_Product $parent,
        array $childPrice,
    ): Mage_Catalog_Model_Product {
        $renderChild = clone $child;
        $renderChild->setStoreId((int) $parent->getStoreId());
        $renderChild->setData('price', (float) $childPrice['regular']);
        $renderChild->setFinalPrice((float) $childPrice['final']);
        $renderChild->setData('tax_class_id', $parent->getData('tax_class_id'));
        if ($parent->getCustomerGroupId() !== null) {
            $renderChild->setCustomerGroupId($parent->getCustomerGroupId());
        }
        $this->prepareVariantPriceHistory($renderChild, $parent, (float) $childPrice['final']);
        return $renderChild;
    }

    protected function getChildQtyIncrements(Mage_Catalog_Model_Product $child): ?float
    {
        $stockItem = $child->getStockItem();
        $stockItem ??= Mage::getModel('cataloginventory/stock_item')->loadByProduct($child);
        if (!$stockItem instanceof Mage_CatalogInventory_Model_Stock_Item) {
            return null;
        }
        $increments = $stockItem->getQtyIncrements();
        return $increments !== false && $increments > 0 ? (float) $increments : null;
    }

    /**
     * @return array{regularPrice: string, specialPrice: string, exclTax: string, inclTax: string, qtyIncrements: string, inStock: string, outOfStock: string}
     */
    protected function getPriceBoxLabels(): array
    {
        $specialPrice = Mage::getSingleton('eav/config')
            ->getAttribute(Mage_Catalog_Model_Product::ENTITY, 'special_price');
        $specialPriceLabel = $specialPrice && $specialPrice->getStoreLabel()
            ? (string) $specialPrice->getStoreLabel()
            : $this->__('Special Price:');

        /** @var Mage_Tax_Helper_Data $taxHelper */
        $taxHelper = Mage::helper('tax');
        /** @var Mage_Catalog_Helper_Data $catalogHelper */
        $catalogHelper = Mage::helper('catalog');

        return [
            'regularPrice' => $this->__('Regular Price:'),
            'specialPrice' => $specialPriceLabel,
            'exclTax' => $taxHelper->__('Excl. Tax:'),
            'inclTax' => $taxHelper->__('Incl. Tax:'),
            'qtyIncrements' => $this->__('This product is available for purchase in increments of %s only.'),
            'inStock' => $catalogHelper->__('In stock'),
            'outOfStock' => $catalogHelper->__('Out of stock'),
        ];
    }

}
