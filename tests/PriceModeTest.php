<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 */

declare(strict_types=1);

test('mode constants and config path are stable', function () {
    expect(MM_ConfigurableChildPrice_Helper_Data::XML_PATH_ENABLED)
        ->toBe('catalog/configurablechildprice/enabled')
        ->and(MM_ConfigurableChildPrice_Helper_Data::ATTRIBUTE_CODE)
        ->toBe('configurable_child_price_mode')
        ->and(MM_ConfigurableChildPrice_Helper_Data::MODE_DEFAULT)->toBe(0)
        ->and(MM_ConfigurableChildPrice_Helper_Data::MODE_CHILD)->toBe(1)
        ->and(MM_ConfigurableChildPrice_Helper_Data::MODE_PARENT)->toBe(2);
});

test('helper reads the per-product mode from product data', function () {
    $helper = new MM_ConfigurableChildPrice_Helper_Data();
    $product = new Mage_Catalog_Model_Product();

    $product->setData(MM_ConfigurableChildPrice_Helper_Data::ATTRIBUTE_CODE, MM_ConfigurableChildPrice_Helper_Data::MODE_CHILD);
    expect($helper->getProductMode($product))->toBe(MM_ConfigurableChildPrice_Helper_Data::MODE_CHILD)
        ->and($helper->isChildPriceModeForProduct($product))->toBeTrue();

    $product->setData(MM_ConfigurableChildPrice_Helper_Data::ATTRIBUTE_CODE, MM_ConfigurableChildPrice_Helper_Data::MODE_PARENT);
    expect($helper->getProductMode($product))->toBe(MM_ConfigurableChildPrice_Helper_Data::MODE_PARENT)
        ->and($helper->isChildPriceModeForProduct($product))->toBeFalse();

    $product->setData(MM_ConfigurableChildPrice_Helper_Data::ATTRIBUTE_CODE, '');
    expect($helper->getProductMode($product))->toBe(MM_ConfigurableChildPrice_Helper_Data::MODE_DEFAULT);
});

test('helper reads the product mode by id when the attribute data is not loaded', function () {
    $helper = new class extends MM_ConfigurableChildPrice_Helper_Data {
        public int $requestedProductId = 0;

        #[Override]
        public function getProductModeById(int $productId): int
        {
            $this->requestedProductId = $productId;
            return self::MODE_CHILD;
        }
    };
    $product = new Mage_Catalog_Model_Product();
    $product->setIdFieldName('entity_id')->setData('entity_id', 123);

    expect($helper->getProductMode($product))->toBe(MM_ConfigurableChildPrice_Helper_Data::MODE_CHILD)
        ->and($helper->isChildPriceModeForProduct($product))->toBeTrue()
        ->and($helper->requestedProductId)->toBe(123);
});

test('prepareChild copies store and customer group from the parent', function () {
    $priceModel = new MM_ConfigurableChildPrice_Model_Product_Type_Configurable_Price();
    $parent = (new Mage_Catalog_Model_Product())->setStoreId(4)->setCustomerGroupId(2);
    $child = (new Mage_Catalog_Model_Product())->setStoreId(1)->setCustomerGroupId(0);

    $priceModel->prepareChild($parent, $child);

    expect($child->getStoreId())->toBe(4)
        ->and($child->getCustomerGroupId())->toBe(2);
});
