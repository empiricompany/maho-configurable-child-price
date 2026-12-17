<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

class MM_ConfigurableChildPrice_Model_Observer
{
    /** @var array<int, list<int>> */
    private static array $parentIdsBeforeDelete = [];

    #[Maho\Config\Observer('catalog_product_save_commit_after')]
    public function cleanParentCacheAfterSave(Maho\Event\Observer $observer): void
    {
        try {
            $event = $observer->getEvent();
            $product = $event?->getProduct();
            if (!$product instanceof Mage_Catalog_Model_Product) {
                return;
            }
            $this->cleanParentCaches($product);
            $productId = (int) $product->getId();
            $parentIds = $this->getParentIds($productId);
            $parentIds[] = $productId;
            (new MM_ConfigurableChildPrice_Model_ParentPriceMirror())->syncParents($parentIds);
        } catch (\Throwable $e) {
            Mage::logException($e);
        }
    }

    #[Maho\Config\Observer('catalog_product_delete_before')]
    public function cleanParentCacheBeforeDelete(Maho\Event\Observer $observer): void
    {
        try {
            $event = $observer->getEvent();
            $product = $event?->getProduct();
            if (!$product instanceof Mage_Catalog_Model_Product) {
                return;
            }
            $productId = (int) $product->getId();
            $parentIds = $this->getParentIds($productId);
            if ($parentIds !== []) {
                self::$parentIdsBeforeDelete[$productId] = $parentIds;
            }
            $this->cleanParentCaches($product);
        } catch (\Throwable $e) {
            Mage::logException($e);
        }
    }

    #[Maho\Config\Observer('catalog_product_delete_after_done')]
    public function syncParentPricesAfterDelete(Maho\Event\Observer $observer): void
    {
        try {
            $event = $observer->getEvent();
            $product = $event?->getProduct();
            if (!$product instanceof Mage_Catalog_Model_Product) {
                return;
            }
            $productId = (int) $product->getId();
            $parentIds = self::$parentIdsBeforeDelete[$productId] ?? [];
            unset(self::$parentIdsBeforeDelete[$productId]);
            if ($parentIds !== []) {
                (new MM_ConfigurableChildPrice_Model_ParentPriceMirror())->syncParents($parentIds);
            }
        } catch (\Throwable $e) {
            Mage::logException($e);
        }
    }

    #[Maho\Config\Observer('cataloginventory_stock_item_save_after')]
    public function syncParentPricesAfterStockSave(Maho\Event\Observer $observer): void
    {
        try {
            $event = $observer->getEvent();
            if ($event === null) {
                return;
            }
            $item = $event->getItem();
            if (!$item instanceof Mage_CatalogInventory_Model_Stock_Item) {
                return;
            }
            $parentIds = $this->getParentIds((int) $item->getProductId());
            if ($parentIds !== []) {
                (new MM_ConfigurableChildPrice_Model_ParentPriceMirror())->syncParents($parentIds);
            }
        } catch (\Throwable $e) {
            Mage::logException($e);
        }
    }

    #[Maho\Config\Observer('admin_system_config_changed_section_catalog')]
    public function cleanCatalogProductCacheAfterConfigChange(Maho\Event\Observer $observer): void
    {
        try {
            Mage::app()->cleanCache([Mage_Catalog_Model_Product::CACHE_TAG]);
        } catch (\Throwable $e) {
            Mage::logException($e);
        }
    }

    #[Maho\Config\Observer('catalog_product_view_config')]
    public function addConfigurableChildPriceOptions(Maho\Event\Observer $observer): void
    {
        try {
            $event = $observer->getEvent();
            if ($event === null) {
                return;
            }

            /** @var \Maho\DataObject $response */
            $response = $event->getResponseObject();
            /** @var Mage_Catalog_Model_Product|null $product */
            $product = $event->getData('product');
            if (!$product instanceof Mage_Catalog_Model_Product) {
                $product = Mage::registry('current_product');
            }
            if (!$product instanceof Mage_Catalog_Model_Product
                || $product->getTypeId() !== Mage_Catalog_Model_Product_Type::TYPE_CONFIGURABLE
            ) {
                return;
            }

            /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
            $helper = Mage::helper('configurablechildprice');
            if (!$helper->isChildPriceModeForProduct($product)) {
                return;
            }

            $options = $response->getAdditionalOptions();
            if (!is_array($options)) {
                $options = [];
            }

            $priceModel = $helper->getConfigurablePriceModel($product);
            $from = $priceModel->getFromPrice($product) ?? ['final' => 0.0, 'regular' => 0.0];

            $clone = clone $product;
            $clone->setData('price', (float) $from['regular']);
            $clone->setFinalPrice((float) $from['final']);
            $clone->setData('tier_price', []);
            $clone->setData('group_price', []);

            /** @var Mage_Catalog_Helper_Product_Type_Composite $compositeHelper */
            $compositeHelper = Mage::helper('catalog/product_type_composite');
            $jsonConfig = $compositeHelper->prepareJsonProductConfig($clone);

            $options['productPrice'] = $jsonConfig['productPrice'];
            $options['productOldPrice'] = $jsonConfig['productOldPrice'];
            $options['priceInclTax'] = $jsonConfig['priceInclTax'];
            $options['priceExclTax'] = $jsonConfig['priceExclTax'];
            $options['defaultTax'] = $jsonConfig['defaultTax'];
            $options['currentTax'] = $jsonConfig['currentTax'];
            $options['tierPrices'] = [];
            $options['tierPricesInclTax'] = [];
            $response->setAdditionalOptions($options);
        } catch (\Throwable $e) {
            Mage::logException($e);
        }
    }

    private function cleanParentCaches(Mage_Catalog_Model_Product $product): void
    {
        $productId = (int) $product->getId();
        if ($productId <= 0) {
            return;
        }

        $parentIds = $this->getParentIds($productId);
        if ($parentIds === []) {
            return;
        }

        /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
        $helper = Mage::helper('configurablechildprice');
        foreach ($parentIds as $parentId) {
            if (!$helper->isChildPriceModeForProductId($parentId, $product->getStoreId())) {
                continue;
            }
            Mage::getModel('catalog/product')
                ->setId($parentId)
                ->cleanModelCache();
        }
    }

    /**
     * @return list<int>
     */
    private function getParentIds(int $productId): array
    {
        if ($productId <= 0) {
            return [];
        }

        $parentIds = Mage::getResourceSingleton('catalog/product_type_configurable')
            ->getParentIdsByChild($productId);

        return array_values(array_unique(array_map(intval(...), $parentIds)));
    }
}
