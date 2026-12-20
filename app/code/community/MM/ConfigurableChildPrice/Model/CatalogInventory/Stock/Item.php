<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

class MM_ConfigurableChildPrice_Model_CatalogInventory_Stock_Item extends Mage_CatalogInventory_Model_Stock_Item
{
    /** @var array<int, float|false> */
    private array $childQtyIncrementsCache = [];

    #[\Override]
    public function getQtyIncrements(): float|false
    {
        $product = $this->getProduct();
        if (!$product instanceof Mage_Catalog_Model_Product
            || $product->getTypeId() !== Mage_Catalog_Model_Product_Type::TYPE_CONFIGURABLE
        ) {
            return parent::getQtyIncrements();
        }

        /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
        $helper = Mage::helper('configurablechildprice');
        if (!$helper->isChildPriceModeForProduct($product)) {
            return parent::getQtyIncrements();
        }

        $priceModel = $helper->getConfigurablePriceModel($product);
        $child = $priceModel->getSelectedChild($product, !$priceModel->isQuoteItemProduct($product));
        if ($child === null) {
            return false;
        }
        $childId = (int) $child->getId();
        if (array_key_exists($childId, $this->childQtyIncrementsCache)) {
            return $this->childQtyIncrementsCache[$childId];
        }

        $stockItem = $child->getStockItem();
        $stockItem ??= Mage::getModel('cataloginventory/stock_item')->loadByProduct($child);
        if (!$stockItem instanceof Mage_CatalogInventory_Model_Stock_Item) {
            return $this->childQtyIncrementsCache[$childId] = false;
        }
        return $this->childQtyIncrementsCache[$childId] = $stockItem->getQtyIncrements();
    }
}
