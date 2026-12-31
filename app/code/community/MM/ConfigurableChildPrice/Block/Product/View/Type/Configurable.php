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

        $config = Mage::helper('core')->jsonDecode($json);
        if (!is_array($config)) {
            return $json;
        }

        $priceModel = $helper->getConfigurablePriceModel($product);
        $childPriceMap = $priceModel->getChildPrices($product);
        $childPrices = [];
        foreach ($this->getAllowProducts() as $child) {
            if (!$child instanceof Mage_Catalog_Model_Product || !$priceModel->isChildAvailable($child)) {
                continue;
            }
            $childId = (int) $child->getId();
            if (!isset($childPriceMap[$childId])) {
                continue;
            }
            $displayPrices = $this->getDisplayPrices(
                $product,
                $child,
                $childPriceMap[$childId]['final'],
                $childPriceMap[$childId]['regular'],
            );
            $entry = [
                'price' => $displayPrices['price'],
                'oldPrice' => $displayPrices['oldPrice'],
            ];
            $priceHtml = $this->getChildPriceHtml($child, $product, $childPriceMap[$childId]);
            if ($priceHtml !== '') {
                $entry['priceHtml'] = $priceHtml;
            }
            if ($this->hasChildTierPrices($child)) {
                $tierHtml = $this->getChildTierPriceHtml($child, $product, $childPriceMap[$childId]);
                if ($tierHtml !== '') {
                    $entry['tierHtml'] = $tierHtml;
                }
            }
            $qtyIncrements = $this->getChildQtyIncrements($child);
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
            $fromDisplayPrices = ['price' => 0.0, 'oldPrice' => 0.0];
        }
        $fromPrice = [
            'price' => $fromDisplayPrices['price'],
            'oldPrice' => $fromDisplayPrices['oldPrice'],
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
        if (isset($config['variantOldPrices']) && is_array($config['variantOldPrices'])) {
            foreach ($childPrices as $childId => $entry) {
                $config['variantOldPrices'][$childId] = $entry['oldPrice'] > $entry['price']
                    ? $entry['oldPrice']
                    : null;
            }
        }

        if (isset($config['attributes']) && is_array($config['attributes'])) {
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
        }

        return Mage::helper('core')->jsonEncode($config);
    }

    protected function roundConvertedPrice(Mage_Catalog_Model_Product $product, float $price): float
    {
        $store = Mage::app()->getStore($product->getStoreId());
        return $store->roundPrice((float) $store->convertPrice($price));
    }

    /**
     * Price and old price sent to the client. When Maho_PriceHistory applies, the old price is the crossed-out
     * price of the history; when the store announces no reduction, the old price equals the price so the price
     * box stays empty of old price and badge.
     *
     * @return array{price: float, oldPrice: float}
     */
    protected function getDisplayPrices(
        Mage_Catalog_Model_Product $parent,
        Mage_Catalog_Model_Product $source,
        float $final,
        float $regular,
    ): array {
        $price = $this->roundConvertedPrice($parent, $final);
        if (!$source->hasData('crossed_out_price')) {
            return ['price' => $price, 'oldPrice' => $this->roundConvertedPrice($parent, $regular)];
        }
        $crossedOut = $source->getData('crossed_out_price');
        $crossedOutFinal = $source->getData('crossed_out_final_price');
        if ($crossedOut === null
            || ($crossedOutFinal !== null && abs((float) $crossedOutFinal - $final) >= 0.005)
        ) {
            return ['price' => $price, 'oldPrice' => $price];
        }
        $oldPrice = $this->roundConvertedPrice($parent, (float) $crossedOut);
        return ['price' => $price, 'oldPrice' => $oldPrice > $price ? $oldPrice : $price];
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

        $renderChild = clone $child;
        $renderChild->setStoreId((int) $parent->getStoreId());
        $renderChild->setData('price', (float) $childPrice['regular']);
        $renderChild->setFinalPrice((float) $childPrice['final']);
        $renderChild->setData('tax_class_id', $parent->getData('tax_class_id'));
        if ($parent->getCustomerGroupId() !== null) {
            $renderChild->setCustomerGroupId($parent->getCustomerGroupId());
        }

        $block = $layout->createBlock('configurablechildprice/catalog_product_price')
            ->setTemplate($template)
            ->setProduct($renderChild)
            ->setInGrouped($renderChild->isGrouped())
            ->setParent($parent);
        return trim((string) $block->toHtml());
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
