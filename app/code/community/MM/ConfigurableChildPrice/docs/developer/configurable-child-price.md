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
- Product type rewrite `catalog/product_type_configurable` (`MM_ConfigurableChildPrice_Model_Product_Type_Configurable`):
  `getSku()` keeps the string return type while the backend duplicate saves the new configurable product before its SKU is assigned.
- Price model rewrite `catalog/product_type_configurable_price` (`MM_ConfigurableChildPrice_Model_Product_Type_Configurable_Price`):
  `isChildPriceMode()`, `getSelectedChild()`, `getChildById()`, `getChildren()`, `isChildAvailable()`,
  `getChildPrices()`, `getFromPrice()`, `getVariantPriceMap()`, `prepareChild()`, `getFinalPrice()`,
  `getChildFinalPrice()`, `getEffectiveChildFinalPrice()`, `getParentCatalogRuleData()`, and
  `isQuoteItemProduct()`.
  `getParentCatalogRuleData()` returns the active parent rule price and its `earliest_end_date`;
  `getChildPrices()` and `getVariantPriceMap()` include the pre-rule `raw_final` alongside the
  effective `final`.
  `getEffectiveChildFinalPrice()` computes the child final price, then dispatches
  `catalog_product_get_final_price` on a clone of the parent so parent catalog rules apply with `min`;
  `getChildPrices()`, `getFromPrice()`, `getVariantPriceMap()` and the `getChildFinalPrice()` override
  all return effective prices. `getFinalPrice()` uses the selected effective child price, applies parent
  custom options, and dispatches the parent rule once without duplicating it in the no-selection branch.
  The selected child is loaded fresh by ID with the
  parent store (so price, special, group and tier data are always available) and attached to the
  `simple_product` quote item option when present. `getChildById()` and `getSelectedChild()` validate
  storefront eligibility by default, matching `getChildren()`: the child must be enabled, have no
  required options and belong to the parent store's website. `isQuoteItemProduct()` detects quote item
  products carrying `Mage_Sales_Model_Quote_Item_Option` custom options; `getFinalPrice()` skips the
  eligibility check only in that context, so an existing cart line keeps pricing its selected child if
  the child is later disabled, unassigned or gains required options; storefront and wishlist paths
  remain strict. `getChildren()` and `getChildPrices()` accept an available-only flag; `getFromPrice()`
  uses in-stock children first (falling back to all enabled children only when none is in stock) so
  out-of-stock options do not set the displayed starting price.
- `cataloginventory/stock_item` rewrite (`MM_ConfigurableChildPrice_Model_CatalogInventory_Stock_Item`):
  in child price mode on a configurable product, `getQtyIncrements()` resolves the increments of the
  selected child using the same quote item context rule as `getFinalPrice()` (none when no child is
  selected), so the core cart validation on `sales_quote_item_qty_set_after` enforces the child's
  increments instead of the parent's, and existing quote lines keep the selected child's increments if
  the child is later disabled, unassigned or gains required options.
- Indexer rewrite `catalog/product_indexer_price_configurable`:
  child-mode parents are aggregated from the current index table: `price` (index list price) is the
  lowest child list price among the cheapest child final prices, `final_price` and `min_price` are the
  lowest child final price, `max_price` the highest child final price, and `tier_price` / `group_price`
  the lowest child values. Parent `prepare_catalog_product_price_index_table` runs again on child-mode
  rows after aggregation so parent catalog rules apply with `min`; custom option maximums also join the
  active parent rule price so percentage options use the rule-capped child base. Parent-mode parents
  keep the core configurable option delta branch.
  The module reuses the core temporary tables through
  `_getConfigurableOptionAggregateTable()` and `_getConfigurableOptionPriceTable()`.
- `catalog/product_indexer_price` rewrite adds `catalog/configurablechildprice/enabled` to
  `$_relatedConfigSettings` and `configurable_child_price_mode` to `_getDependentAttributes()`,
  so a global or per-product mode change marks Product Prices for reindexing.
- Parent price mirror `Model/ParentPriceMirror.php` (`MM_ConfigurableChildPrice_Model_ParentPriceMirror`):
  `syncParents()` and `syncAll()` compute the cheapest available child "From" values per assigned website
  in the website default store with the guest customer group. They write `price`, `special_price` and
  empty parent special dates at website scope through `Mage_Catalog_Model_Resource_Product_Action` directly
  (no indexer events), plus store 0 fallback from the default or first assigned website. Changed parents
  clean their product cache tags and, when `MM_ProductLabels` is enabled, call
  `MM_ProductLabels_Model_Indexer::reindexList()` inside try/catch. Parent pricing, cart, index and
  storefront blocks keep reading child prices and ignore the mirrored parent attributes.
- `Model/Cron.php` (`MM_ConfigurableChildPrice_Model_Cron`): hourly
  `#[Maho\Config\CronJob('configurablechildprice_sync_parent_prices', schedule: '0 * * * *')]` mirror sync
  for special price dates, catalog rules and stock changes.
- Observers, declared with `#[Maho\Config\Observer]` in `Model/Observer.php`:
  - `catalog_product_save_commit_after`: clean the cache tags of child-mode parents of a saved product
    and mirror the saved product and its configurable parents.
  - `catalog_product_delete_before` and `catalog_product_delete_after_done`: capture parent ids, clean
    their cache tags before deletion and mirror the remaining children after the delete.
  - `cataloginventory_stock_item_save_after`: mirror configurable parents of the saved stock item product.
  - `admin_system_config_changed_section_catalog`: clean the generic `catalog_product` cache tag.
  - `catalog_product_view_config`: replace `OptionsPrice` prices with the cheapest child price and clear
    parent tier prices in child mode.
- Price indexer resource `Model/Resource/Product/Indexer/Price/Configurable.php` also calls
  `syncAll()` after `reindexAll()` commit and `syncParents()` after `reindexEntity()`, wrapped in try/catch
  logging, so a full or incremental Product Prices reindex refreshes the mirror.
- Admin price lock: `Block/Adminhtml/Product/Price/Lock.php`
  (`configurablechildprice/adminhtml_product_price_lock`), template
  `configurablechildprice/product-price-lock-config.phtml` and admin layout
  `app/design/adminhtml/default/default/layout/configurablechildprice.xml` output
  `window.configurableChildPriceAdmin.globalEnabled` and load
  `public/js/configurablechildprice/admin-product.js` on product new and edit pages. With the effective mode
  in child price, the script disables `price`, `special_price`, `special_from_date`, `special_to_date`
  and their `*_default` checkboxes, plus the visible controls and buttons of `#tiers_table` and
  `#group_prices_table`; hidden mirror inputs preserve submitted values and unlocking restores any
  server-rendered disabled state. Tier and group price values are neither mirrored nor cleared.
- Storefront overrides:
  - `Block/Product/View/Type/Configurable`: adds `childPrices`, `fromPrice`, `labels` and zeroes option
    deltas in `getJsonConfig()`; child entries include `tierHtml` when the child has tier prices and
    `qtyIncrements` when the child has quantity increments. Out-of-stock children are excluded from
    `childPrices`, matching the core option `products` filtering.
  - `Block/Catalog/Product/Price`: injects the `From` label in listing contexts (`display_minimal_price`
    enabled, unless the template already renders `.minimal-price-link`), renders the cheapest available
    child list and final prices in child mode (also for listing collections), and returns an empty tier
    price block for the parent in child mode. The product detail page shows the cheapest child prices
    without the `From` label. When the product carries a selected child in its custom options, as on the
    wishlist page, sidebar and shared wishlist, it renders that child's regular price and the configured
    final price (including parent custom options and rules) instead of the starting `From` price.
  - `Block/CatalogInventory/Qtyincrements` (`cataloginventory/qtyincrements` rewrite): in child mode on a
    configurable product renders an empty hidden `.configurablechildprice-qty-increments` placeholder, so
    the parent increments message is not shown and the JS fills the selected child increments notice.
  - `public/js/configurablechildprice/product.js`: wraps `Product.Config.prototype.reloadPrice`,
    selects the child from the chosen option values, updates `OptionsPrice`, rebuilds the price box,
    swaps the child tier price HTML, and on a selected child with increments updates the quantity inputs'
    `step`, `min` and `data-qty-increments` attributes, adjusts an invalid quantity to a multiple, and
    shows the localized increments notice. It remembers the shopper's preferred quantity (typing in the
    quantity field) and restores it when switching to a child without increments, while keeping a typed
    value that is already valid, for any positive increment. It also recalculates percent custom-option
    labels in select controls, including tax display variants, and updates existing sticky CTA quantity
    inputs. It wraps
    `Product.ConfigurableSwatches.prototype.setStockStatus` to preserve the availability label markup
    (`.label` and `.value` spans) and update the value text between the localized in-stock and
    out-of-stock labels, since the core swatch script replaces the whole element text only on
    out-of-stock and then cannot restore the in-stock text.
  - `Helper/ConfigurableSwatches/ListPrice`: writes swatch price deltas relative to the cheapest child.
  - `Block/StructuredData/Jsonld/Product`: uses effective child final prices for variant offers and
    aggregate prices, applies the parent tax class to variant offers and collected prices, and sets
    variant `priceValidUntil` to the parent catalog rule end date when the rule is the effective price
    (falling back to the standard 30-day date when the rule has no end date), otherwise to the child
    special-price validity.
  - `Block/Checkout/Cart/Item/Renderer/Configurable`: in child price mode uses the image of the selected
    child product for the cart and minicart thumbnail, falling back to the parent image when the child
    has no image. Parent mode keeps the core `checkout/cart/configurable_product_image` setting.
  - `Model/Api/Observer`: observes `api_product_dto_build` in the `api` area and replaces the regular
    `variants[*].price` of a configurable product with the child list price from `getVariantPriceMap()`
    when the parent is in child price mode. The final price keeps the value already calculated by the
    core with the selected child attributes and the API customer group; parent mode and listings are
    left unchanged.
- Feed Manager mapper rewrite:
  - `feedmanager/mapper` is rewritten to `MM_ConfigurableChildPrice_Model_FeedManager_Mapper`.
    Core resolves the mapper through `Mage::getModel('feedmanager/mapper', $feed)` in the feed
    generator, batch generator, field discovery (`Feed_Fields`) and the admin CSV, JSON and XML
    preview actions, so generated feeds, batch generation and previews all use the module mapper.
  - `Model/FeedManager/Mapper` extends `Maho_FeedManager_Model_Mapper` and overrides protected
    `_getVariantPrices()`: in child price mode it returns the selected child's list price, final price
    (with parent catalog rules applied), special price and special dates, caching child price data per
    parent. In parent mode it delegates to `parent::_getVariantPrices()`. Both `_applyVariantPrices()`
    and `_withVariantPrices()` use this method, so dynamic rules see the child prices too.
- Content Negotiation observer:
  - `Model/ContentNegotiation/Observer` observes `contentnegotiation_product_variants_build`, dispatched
    by `Maho_ContentNegotiation_Model_Renderer_Product::variantTable()` after the core builds the default
    variant rows. Core support was merged via [MahoCommerce/maho#2162](https://github.com/MahoCommerce/maho/pull/2162)
    in `0b3c8d0ef`.
  - In child price mode for a configurable product, the observer replaces the `price` of every variant
    row matched by child product ID with the child final price from `getVariantPriceMap()` with parent
    catalog rules applied. Rows with `child` null, parent mode and non-configurable products keep the
    core defaults. The core still renders the table, formats prices with `displayPrice()`/`formatPrice()`,
    escapes cells and caches the document; there is no renderer rewrite.
- Feed Manager core support: upstream PR [MahoCommerce/maho#2161](https://github.com/MahoCommerce/maho/pull/2161)
  was merged in `388d75c14`. The package uses only the `feedmanager/mapper` rewrite; the former
  `feedmanager/generator` and `feedmanager/generator_batch` overrides were removed. Keep the core
  version aligned with that commit or later so field discovery, previews, batch and generation keep
  resolving the mapper through the model factory.
- Broader Content Negotiation core follow-up: a wider refactor can still move variant price calculation
  to one public method on the configurable price model and route Feed Manager,
  `Maho_ContentNegotiation_Model_Renderer_Product` and the product API through it, removing the need
  for the Content Negotiation observer and API observer overrides in this package.
