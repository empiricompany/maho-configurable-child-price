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

    private static ?string $enabledBeforeConfigSave = null;

    #[Maho\Config\Observer('catalog_product_collection_load_after')]
    public function preloadProductModes(Maho\Event\Observer $observer): void
    {
        try {
            $collection = $observer->getEvent()?->getCollection();
            if (!$collection instanceof Mage_Catalog_Model_Resource_Product_Collection) {
                return;
            }
            $ids = [];
            foreach ($collection as $product) {
                if ($product->getTypeId() === Mage_Catalog_Model_Product_Type::TYPE_CONFIGURABLE) {
                    $ids[] = (int) $product->getId();
                }
            }
            if ($ids !== []) {
                /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
                $helper = Mage::helper('configurablechildprice');
                $helper->preloadProductModes($ids);
            }
        } catch (\Throwable $e) {
            Mage::logException($e);
        }
    }

    #[Maho\Config\Observer('catalog_product_save_commit_after')]
    public function cleanParentCacheAfterSave(Maho\Event\Observer $observer): void
    {
        try {
            $event = $observer->getEvent();
            $product = $event?->getProduct();
            if (!$product instanceof Mage_Catalog_Model_Product) {
                return;
            }
            $productId = (int) $product->getId();
            if ($productId <= 0) {
                return;
            }
            /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
            $helper = Mage::helper('configurablechildprice');
            $helper->clearProductModeCache($productId);

            $parentIds = $this->getParentIds($productId);
            $this->cleanParentCaches($parentIds);
            $parentIds = $this->filterChildModeParentIds($parentIds);

            $syncIds = $parentIds;
            if ($product->getTypeId() === Mage_Catalog_Model_Product_Type::TYPE_CONFIGURABLE
                && $helper->isChildPriceModeForProduct($product)
            ) {
                $syncIds[] = $productId;
            }
            if ($syncIds !== []) {
                $this->getMirror()->syncParents(array_values(array_unique($syncIds)));
            }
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
            /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
            $helper = Mage::helper('configurablechildprice');
            $helper->clearProductModeCache((int) $product->getId());
            $productId = (int) $product->getId();
            $parentIds = $this->filterChildModeParentIds($this->getParentIds($productId));
            if ($parentIds !== []) {
                self::$parentIdsBeforeDelete[$productId] = $parentIds;
            }
            $this->cleanParentCaches($parentIds);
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
                $this->getMirror()->syncParents($parentIds);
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
            $parentIds = $this->filterChildModeParentIds($this->getParentIds((int) $item->getProductId()));
            if ($parentIds !== []) {
                $this->getMirror()->syncParents($parentIds);
            }
        } catch (\Throwable $e) {
            Mage::logException($e);
        }
    }

    #[Maho\Config\Observer('catalog_product_index_price_update_after')]
    public function syncParentPricesAfterPriceIndex(Maho\Event\Observer $observer): void
    {
        try {
            $event = $observer->getEvent();
            if ($event === null) {
                return;
            }
            $entityIds = $event->getEntityIds();
            if ($entityIds === null) {
                $this->getMirror()->syncAll();
                return;
            }
            if (!is_array($entityIds) || $entityIds === []) {
                return;
            }
            $parentIds = $this->filterChildModeParentIds(array_values(array_unique(array_map(intval(...), $entityIds))));
            if ($parentIds !== []) {
                $this->getMirror()->syncParents($parentIds);
            }
        } catch (\Throwable $e) {
            Mage::logException($e);
        }
    }

    #[Maho\Config\Observer('controller_action_predispatch_adminhtml_system_config_save', area: 'adminhtml')]
    public function captureEnabledBeforeConfigSave(Maho\Event\Observer $observer): void
    {
        self::$enabledBeforeConfigSave = Mage::getStoreConfigFlag(
            MM_ConfigurableChildPrice_Helper_Data::XML_PATH_ENABLED,
            0,
        ) ? '1' : '0';
    }

    #[Maho\Config\Observer('admin_system_config_changed_section_catalog')]
    public function cleanCatalogProductCacheAfterConfigChange(Maho\Event\Observer $observer): void
    {
        try {
            $enabled = Mage::getStoreConfigFlag(MM_ConfigurableChildPrice_Helper_Data::XML_PATH_ENABLED, 0);
            $enabledBefore = self::$enabledBeforeConfigSave;
            self::$enabledBeforeConfigSave = null;
            if ($enabledBefore !== null && $enabledBefore === ($enabled ? '1' : '0')) {
                return;
            }

            /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
            $helper = Mage::helper('configurablechildprice');
            $helper->clearProductModeCache();
            Mage::app()->cleanCache([Mage_Catalog_Model_Product::CACHE_TAG]);
            if ($enabled) {
                $this->getMirror()->syncAll();
            }
        } catch (\Throwable $e) {
            Mage::logException($e);
        }
    }

    #[Maho\Config\Observer('controller_action_layout_load_before', area: 'frontend')]
    public function addChildPriceLayoutHandle(Maho\Event\Observer $observer): void
    {
        try {
            $event = $observer->getEvent();
            if ($event === null) {
                return;
            }
            $layout = $event->getLayout();
            if (!$layout instanceof Mage_Core_Model_Layout) {
                return;
            }
            $update = $layout->getUpdate();
            if (!$update instanceof Mage_Core_Model_Layout_Update) {
                return;
            }

            /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
            $helper = Mage::helper('configurablechildprice');
            $product = Mage::registry('current_product');
            if ($product instanceof Mage_Catalog_Model_Product
                && $product->getTypeId() === Mage_Catalog_Model_Product_Type::TYPE_CONFIGURABLE
                && $helper->isChildPriceModeForProduct($product)
            ) {
                $update->addHandle('configurablechildprice_product_view');
                return;
            }

            $action = $event->getAction();
            if ($action instanceof Mage_Core_Controller_Varien_Action
                && in_array($action->getFullActionName(), [
                    'catalog_category_view',
                    'catalogsearch_result_index',
                    'catalog_product_compare_index',
                ], true)
            ) {
                $update->addHandle('configurablechildprice_listing');
            }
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

    /**
     * @param list<int> $parentIds
     */
    private function cleanParentCaches(array $parentIds): void
    {
        foreach ($parentIds as $parentId) {
            Mage::getModel('catalog/product')
                ->setId($parentId)
                ->cleanModelCache();
        }
    }

    /**
     * @param list<int> $parentIds
     * @return list<int>
     */
    private function filterChildModeParentIds(array $parentIds): array
    {
        if ($parentIds === []) {
            return [];
        }
        /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
        $helper = Mage::helper('configurablechildprice');
        return array_values(array_filter(
            $parentIds,
            static fn(int $parentId): bool => $helper->isChildPriceModeForProductId($parentId),
        ));
    }

    private function getMirror(): MM_ConfigurableChildPrice_Service_Parent_Price_Mirror
    {
        $mirror = Mage::getService('configurablechildprice/parent_price_mirror');
        if (!$mirror instanceof MM_ConfigurableChildPrice_Service_Parent_Price_Mirror) {
            throw new \RuntimeException('The parent price mirror service is not available.');
        }
        return $mirror;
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
