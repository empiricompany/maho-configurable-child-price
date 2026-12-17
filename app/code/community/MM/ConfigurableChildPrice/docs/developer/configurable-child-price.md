---
description: Technical notes for the Configurable Child Price module: price model methods, indexer branches, storefront overrides and known consumer gaps.
---

<!--
SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
SPDX-License-Identifier: OSL-3.0
-->


# Configurable child price: developer notes

- Module: `MM_ConfigurableChildPrice`, code under `app/code/community/MM/ConfigurableChildPrice/`.
- Global setting: `catalog/configurablechildprice/enabled`, default `0`, default scope only.
- Product attribute: `configurable_child_price_mode` (global, `Prices` group, configurable products only).
  Values: `0` use global setting (default), `1` child product price, `2` parent price with option deltas.
- Helper `MM_ConfigurableChildPrice_Helper_Data`:
  `isEnabled()`, `getProductMode()`, `getProductModeById()`, `isChildPriceModeForProduct()`,
  `isChildPriceModeForProductId()`, `getConfigurablePriceModel()`.
- Price model rewrite `catalog/product_type_configurable_price` (`MM_ConfigurableChildPrice_Model_Product_Type_Configurable_Price`):
  `isChildPriceMode()`, `getSelectedChild()`, `getChildById()`, `getChildren()`, `isChildAvailable()`,
  `getChildPrices()`, `getFromPrice()`, `getVariantPriceMap()`, `prepareChild()`, and `getFinalPrice()`.
  `getFinalPrice()` uses the selected child final price, then dispatches `catalog_product_get_final_price`
  on the parent and applies parent custom options. The selected child is loaded fresh by ID with the
  parent store (so price, special, group and tier data are always available) and attached to the
  `simple_product` quote item option when present. `getChildren()` and `getChildPrices()` accept an
  available-only flag; `getFromPrice()` uses in-stock children first (falling back to all enabled
  children only when none is in stock) so out-of-stock options do not set the displayed starting price.
- `cataloginventory/stock_item` rewrite (`MM_ConfigurableChildPrice_Model_CatalogInventory_Stock_Item`):
  in child price mode on a configurable product, `getQtyIncrements()` resolves the increments of the
  selected child (none when no child is selected), so the core cart validation on
  `sales_quote_item_qty_set_after` enforces the child's increments instead of the parent's.
- Indexer rewrite `catalog/product_indexer_price_configurable`:
  child-mode parents are aggregated from the current index table: `price` (index list price) is the
  lowest child list price among the cheapest child final prices, `final_price` and `min_price` are the
  lowest child final price, `max_price` the highest child final price, and `tier_price` / `group_price`
  the lowest child values. Parent `prepare_catalog_product_price_index_table` runs again on child-mode
  rows after aggregation so parent catalog rules apply with `min`. Parent-mode parents keep the core
  configurable option delta branch.
  The module reuses the core temporary tables through
  `_getConfigurableOptionAggregateTable()` and `_getConfigurableOptionPriceTable()`.
- `catalog/product_indexer_price` rewrite adds `catalog/configurablechildprice/enabled` to
  `$_relatedConfigSettings` and `configurable_child_price_mode` to `_getDependentAttributes()`,
  so a global or per-product mode change marks Product Prices for reindexing.
- Observers, declared with `#[Maho\Config\Observer]` in `Model/Observer.php`:
  - `catalog_product_save_commit_after`: clean the cache tags of child-mode parents of a saved product.
  - `catalog_product_delete_before`: clean the cache tags of child-mode parents before the child is deleted.
  - `admin_system_config_changed_section_catalog`: clean the generic `catalog_product` cache tag.
  - `catalog_product_view_config`: replace `OptionsPrice` prices with the cheapest child price and clear
    parent tier prices in child mode.
- Storefront overrides:
  - `Block/Product/View/Type/Configurable`: adds `childPrices`, `fromPrice`, `labels` and zeroes option
    deltas in `getJsonConfig()`; child entries include `tierHtml` when the child has tier prices and
    `qtyIncrements` when the child has quantity increments. Out-of-stock children are excluded from
    `childPrices`, matching the core option `products` filtering.
  - `Block/Catalog/Product/Price`: injects the `From` label in listing contexts (`display_minimal_price`
    enabled, unless the template already renders `.minimal-price-link`), renders the cheapest available
    child list and final prices in child mode (also for listing collections), and returns an empty tier
    price block for the parent in child mode. The product detail page shows the cheapest child prices
    without the `From` label.
  - `Block/CatalogInventory/Qtyincrements` (`cataloginventory/qtyincrements` rewrite): in child mode on a
    configurable product renders an empty hidden `.configurablechildprice-qty-increments` placeholder, so
    the parent increments message is not shown and the JS fills the selected child increments notice.
  - `public/js/configurablechildprice/product.js`: wraps `Product.Config.prototype.reloadPrice`,
    selects the child from the chosen option values, updates `OptionsPrice`, rebuilds the price box,
    swaps the child tier price HTML, and on a selected child with increments updates the quantity inputs'
    `step`, `min` and `data-qty-increments` attributes, adjusts an invalid quantity to a multiple, and
    shows the localized increments notice. It remembers the shopper's preferred quantity (typing in the
    quantity field) and restores it when switching to a child without increments, while keeping a typed
    value that is already valid. It also updates existing sticky CTA quantity inputs. It wraps
    `Product.ConfigurableSwatches.prototype.setStockStatus` to preserve the availability label markup
    (`.label` and `.value` spans) and update the value text between the localized in-stock and
    out-of-stock labels, since the core swatch script replaces the whole element text only on
    out-of-stock and then cannot restore the in-stock text.
  - `Helper/ConfigurableSwatches/ListPrice`: writes swatch price deltas relative to the cheapest child.
  - `Block/StructuredData/Jsonld/Product`: uses child final prices for variant offers and valid dates.
  - `Block/Checkout/Cart/Item/Renderer/Configurable`: in child price mode uses the image of the selected
    child product for the cart and minicart thumbnail, falling back to the parent image when the child
    has no image. Parent mode keeps the core `checkout/cart/configurable_product_image` setting.
- Known gaps outside this package: `Maho_FeedManager_Model_Mapper`, the private variant table of
  `Maho_ContentNegotiation_Model_Renderer_Product`, and the private `getVariantPrices()` of
  `Mage_Catalog_Api_ProductProvider` still use option price deltas. The core fix is to move variant
  prices to one public method on the configurable price model and route those consumers through it.
