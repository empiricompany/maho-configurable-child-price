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
            $entry = [
                'price' => $this->roundConvertedPrice($product, $childPriceMap[$childId]['final']),
                'oldPrice' => $this->roundConvertedPrice($product, $childPriceMap[$childId]['regular']),
            ];
            $tierHtml = $this->getChildTierPriceHtml($child, $product, $childPriceMap[$childId]);
            if ($tierHtml !== '') {
                $entry['tierHtml'] = $tierHtml;
            }
            $qtyIncrements = $this->getChildQtyIncrements($child);
            if ($qtyIncrements !== null) {
                $entry['qtyIncrements'] = $qtyIncrements;
            }
            $childPrices[$childId] = $entry;
        }

        $from = $priceModel->getFromPrice($product);
        $fromPrice = [
            'price' => $from !== null ? $this->roundConvertedPrice($product, $from['final']) : 0.0,
            'oldPrice' => $from !== null ? $this->roundConvertedPrice($product, $from['regular']) : 0.0,
        ];

        $config['childPrices'] = $childPrices;
        $config['fromPrice'] = $fromPrice;
        $config['basePrice'] = $fromPrice['price'];
        $config['oldPrice'] = $fromPrice['oldPrice'];
        $config['labels'] = $this->getPriceBoxLabels();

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
        $renderChild->setData('price', (float) $childPrice['regular']);
        $renderChild->setFinalPrice((float) $childPrice['final']);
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
     * @return array{regularPrice: string, specialPrice: string, discount: string, exclTax: string, inclTax: string, qtyIncrements: string, inStock: string, outOfStock: string}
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
            'discount' => $this->doesPriceTemplateShowDiscountLabel() ? $this->__('Discount') : '',
            'exclTax' => $taxHelper->__('Excl. Tax:'),
            'inclTax' => $taxHelper->__('Incl. Tax:'),
            'qtyIncrements' => $this->__('This product is available for purchase in increments of %s only.'),
            'inStock' => $catalogHelper->__('In stock'),
            'outOfStock' => $catalogHelper->__('Out of stock'),
        ];
    }

    protected function doesPriceTemplateShowDiscountLabel(): bool
    {
        $path = Mage::getDesign()->getTemplateFilename('catalog/product/price.phtml');
        if (!$path || !is_readable($path)) {
            return false;
        }
        $content = file_get_contents($path);
        return is_string($content) && preg_match('/->__\\(\\s*[\'"]Discount[\'"]\\s*\\)/', $content) === 1;
    }
}
