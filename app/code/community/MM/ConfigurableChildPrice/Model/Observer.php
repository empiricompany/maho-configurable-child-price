<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package MM_ConfigurableChildPrice
 */

declare(strict_types=1);

class MM_ConfigurableChildPrice_Model_Observer
{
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
                if ($product->getTypeId() === Mage_Catalog_Model_Product_Type::TYPE_CONFIGURABLE
                    && !$product->hasData(MM_ConfigurableChildPrice_Helper_Data::ATTRIBUTE_CODE)
                ) {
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
            $this->cleanParentCaches($this->getParentIds($productId));

            if ($product->getTypeId() === Mage_Catalog_Model_Product_Type::TYPE_CONFIGURABLE) {
                $originalMode = (int) ($product->getOrigData(MM_ConfigurableChildPrice_Helper_Data::ATTRIBUTE_CODE) ?? 0);
                $currentMode = (int) ($product->getData(MM_ConfigurableChildPrice_Helper_Data::ATTRIBUTE_CODE) ?? 0);
                if ($originalMode !== $currentMode) {
                    $this->addAdminNotice($helper->__(
                        'Configurable Child Price mode changed. Reindex Product Prices to update catalog prices.',
                    ));
                }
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
            $productId = (int) $product->getId();
            $helper->clearProductModeCache($productId);
            $this->cleanParentCaches($this->getParentIds($productId));
        } catch (\Throwable $e) {
            Mage::logException($e);
        }
    }

    #[Maho\Config\Observer('cataloginventory_stock_item_save_after')]
    public function clearParentCachesAfterStockSave(Maho\Event\Observer $observer): void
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
            $this->cleanParentCaches($parentIds);
            $this->scheduleParentPriceReindex($parentIds);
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
            MM_ConfigurableChildPrice_Model_Product_Type_Configurable_Price::clearCaches();
            Mage::app()->cleanCache([Mage_Catalog_Model_Product::CACHE_TAG]);
            $this->addAdminNotice($helper->__(
                'The Configurable Child Price setting changed. Reindex Product Prices to update catalog prices.',
            ));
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
            $fromListing = $product instanceof Mage_Catalog_Model_Product;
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
            /** @var Mage_Catalog_Helper_Data $catalogHelper */
            $catalogHelper = Mage::helper('catalog');
            if ($catalogHelper->canApplyMsrp($product)) {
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
            if ($fromListing && $priceModel->isPriceHistoryOverrideActive($product)) {
                $clone->setData('crossed_out_price', null);
                $clone->setData('crossed_out_final_price', null);
                $clone->setData('crossed_out_price_period_days', null);
            }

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
        MM_ConfigurableChildPrice_Model_Product_Type_Configurable_Price::clearCaches();
        foreach ($parentIds as $parentId) {
            Mage::getModel('catalog/product')
                ->setId($parentId)
                ->cleanModelCache();
        }
    }

    private function addAdminNotice(string $message): void
    {
        try {
            if (!Mage::app()->getStore()->isAdmin()) {
                return;
            }
            $session = Mage::getSingleton('adminhtml/session');
            if ($session instanceof Mage_Adminhtml_Model_Session) {
                $session->addNotice($message);
            }
        } catch (\Throwable $e) {
            Mage::logException($e);
        }
    }

    /**
     * Queue a partial Product Prices reindex for the child-mode parents whose stock-aware price
     * changed. The event is processed after the Stock Status index, so the aggregate reads fresh
     * stock_status; in manual mode the price indexer process is marked as requiring reindex.
     *
     * @param list<int> $parentIds
     */
    private function scheduleParentPriceReindex(array $parentIds): void
    {
        if ($parentIds === []) {
            return;
        }
        /** @var MM_ConfigurableChildPrice_Helper_Data $helper */
        $helper = Mage::helper('configurablechildprice');
        $childModeParentIds = [];
        foreach ($parentIds as $parentId) {
            if ($helper->isChildPriceModeForProductId($parentId)) {
                $childModeParentIds[] = $parentId;
            }
        }
        if ($childModeParentIds === []) {
            return;
        }
        $massObject = new \Maho\DataObject();
        $massObject->setAttributesData(['force_reindex_required' => 1]);
        $massObject->setProductIds($childModeParentIds);
        Mage::getSingleton('index/indexer')->logEvent(
            $massObject,
            Mage_Catalog_Model_Product::ENTITY,
            Mage_Index_Model_Event::TYPE_MASS_ACTION,
        );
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
