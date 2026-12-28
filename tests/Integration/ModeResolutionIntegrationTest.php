<?php

/**
 * Global setting and per-product mode resolution across pricing surfaces.
 *
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 */

declare(strict_types=1);

namespace Empiricompany\ConfigurableChildPrice\Tests\Integration;

use Mage;
use Mage_Catalog_Model_Resource_Product_Action as ProductAction;
use Mage_Customer_Model_Group as CustomerGroup;
use MM_ConfigurableChildPrice_Helper_Data as Helper;
use MM_ConfigurableChildPrice_Service_Parent_Price_Mirror as ParentPriceMirror;

final class ModeResolutionIntegrationTest extends ConfigurableChildPriceTestCase
{
    public function testGlobalSettingDrivesDefaultModeInPriceCartStorefrontIndexAndMirror(): void
    {
        $fixture = $this->createFixture(['parent_mode' => Helper::MODE_DEFAULT]);
        $parentId = (int) $fixture['parent_id'];
        $helper = Mage::helper('configurablechildprice');
        $mirror = new ParentPriceMirror();

        $this->setGlobalEnabled(false);

        $parent = $this->loadProduct($parentId);
        self::assertFalse($helper->isChildPriceModeForProduct($parent));
        self::assertEqualsWithDelta(999.0, (float) $parent->getFinalPrice(), 0.0001);

        $cart = $this->addSelectedChildToQuote(
            $parentId,
            (int) $fixture['attribute_id'],
            (int) $fixture['value_a'],
        );
        self::assertEqualsWithDelta(999.0, (float) $cart['item']->getPrice(), 0.0001);

        $configBlock = Mage::app()->getLayout()->createBlock('catalog/product_view_type_configurable');
        $configBlock->setProduct($parent);
        $config = Mage::helper('core')->jsonDecode($configBlock->getJsonConfig());
        self::assertIsArray($config);
        self::assertArrayNotHasKey('childPrices', $config);
        self::assertSame([], $mirror->syncParents([$parentId]));

        Mage::getResourceSingleton('catalog/product_indexer_price')->reindexProductIds([$parentId]);
        $row = $this->priceIndexRow($parentId, 1, CustomerGroup::NOT_LOGGED_IN_ID);
        self::assertEqualsWithDelta(999.0, (float) $row['final_price'], 0.0001);

        $this->setGlobalEnabled(true);

        $parent = $this->loadProduct($parentId);
        self::assertTrue($helper->isChildPriceModeForProduct($parent));
        self::assertEqualsWithDelta(10.0, (float) $parent->getFinalPrice(), 0.0001);

        $configBlock = Mage::app()->getLayout()->createBlock('catalog/product_view_type_configurable');
        $configBlock->setProduct($parent);
        $config = Mage::helper('core')->jsonDecode($configBlock->getJsonConfig());
        self::assertIsArray($config);
        self::assertEqualsWithDelta(
            10.0,
            (float) $config['childPrices'][(string) $fixture['child_a_id']]['price'],
            0.0001,
        );
        self::assertEqualsWithDelta(
            20.0,
            (float) $config['childPrices'][(string) $fixture['child_b_id']]['price'],
            0.0001,
        );
        self::assertEqualsWithDelta(10.0, (float) $config['fromPrice']['price'], 0.0001);

        $cart = $this->addSelectedChildToQuote(
            $parentId,
            (int) $fixture['attribute_id'],
            (int) $fixture['value_b'],
        );
        self::assertEqualsWithDelta(20.0, (float) $cart['item']->getPrice(), 0.0001);

        $changed = $mirror->syncParents([$parentId]);
        self::assertContains($parentId, $changed);
        $mirroredParent = $this->loadProduct($parentId, 0);
        self::assertEqualsWithDelta(10.0, (float) $mirroredParent->getPrice(), 0.0001);

        Mage::getResourceSingleton('catalog/product_indexer_price')->reindexProductIds([$parentId]);
        $row = $this->priceIndexRow($parentId, 1, CustomerGroup::NOT_LOGGED_IN_ID);
        self::assertEqualsWithDelta(10.0, (float) $row['price'], 0.0001);
        self::assertEqualsWithDelta(10.0, (float) $row['final_price'], 0.0001);
        self::assertEqualsWithDelta(20.0, (float) $row['max_price'], 0.0001);

        $resource = Mage::getResourceSingleton('catalog/product_action');
        self::assertInstanceOf(ProductAction::class, $resource);
        $resource->updateAttributes([$parentId], ['price' => 999.0, 'special_price' => null], 0);
        $this->setGlobalEnabled(false);
        $parent = $this->loadProduct($parentId);
        self::assertFalse($helper->isChildPriceModeForProduct($parent));
        self::assertEqualsWithDelta(999.0, (float) $parent->getFinalPrice(), 0.0001);

        Mage::getResourceSingleton('catalog/product_indexer_price')->reindexProductIds([$parentId]);
        $row = $this->priceIndexRow($parentId, 1, CustomerGroup::NOT_LOGGED_IN_ID);
        self::assertEqualsWithDelta(999.0, (float) $row['final_price'], 0.0001);
    }

    public function testPerProductModesWinOverGlobalSetting(): void
    {
        $fixture = $this->createFixture(['parent_mode' => Helper::MODE_CHILD]);
        $parentId = (int) $fixture['parent_id'];
        $helper = Mage::helper('configurablechildprice');
        $mirror = new ParentPriceMirror();
        $resource = Mage::getResourceSingleton('catalog/product_action');
        self::assertInstanceOf(ProductAction::class, $resource);

        $this->setGlobalEnabled(false);

        $parent = $this->loadProduct($parentId);
        self::assertTrue($helper->isChildPriceModeForProduct($parent));
        self::assertEqualsWithDelta(10.0, (float) $parent->getFinalPrice(), 0.0001);
        $cart = $this->addSelectedChildToQuote(
            $parentId,
            (int) $fixture['attribute_id'],
            (int) $fixture['value_a'],
        );
        self::assertEqualsWithDelta(10.0, (float) $cart['item']->getPrice(), 0.0001);

        Mage::getResourceSingleton('catalog/product_indexer_price')->reindexProductIds([$parentId]);
        $row = $this->priceIndexRow($parentId, 1, CustomerGroup::NOT_LOGGED_IN_ID);
        self::assertEqualsWithDelta(10.0, (float) $row['final_price'], 0.0001);

        $mirror->syncParents([$parentId]);
        self::assertEqualsWithDelta(10.0, (float) $this->loadProduct($parentId, 0)->getPrice(), 0.0001);

        $resource->updateAttributes([$parentId], [
            'configurable_child_price_mode' => Helper::MODE_PARENT,
            'price' => 30.0,
            'special_price' => null,
        ], 0);
        $this->setGlobalEnabled(true);

        $parent = $this->loadProduct($parentId);
        self::assertFalse($helper->isChildPriceModeForProduct($parent));
        self::assertEqualsWithDelta(30.0, (float) $parent->getFinalPrice(), 0.0001);
        $cart = $this->addSelectedChildToQuote(
            $parentId,
            (int) $fixture['attribute_id'],
            (int) $fixture['value_b'],
        );
        self::assertEqualsWithDelta(30.0, (float) $cart['item']->getPrice(), 0.0001);
        self::assertSame([], $mirror->syncParents([$parentId]));
        self::assertEqualsWithDelta(30.0, (float) $this->loadProduct($parentId, 0)->getPrice(), 0.0001);

        Mage::getResourceSingleton('catalog/product_indexer_price')->reindexProductIds([$parentId]);
        $row = $this->priceIndexRow($parentId, 1, CustomerGroup::NOT_LOGGED_IN_ID);
        self::assertEqualsWithDelta(30.0, (float) $row['final_price'], 0.0001);
    }
}
