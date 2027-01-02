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
- Parent price attributes (`price`, `special_price`, special dates, tier and group prices) are never
  modified by the module. They stay configured for parent mode; consumers that read parent raw price
  attributes must use the product final price or the configurable price model when child mode is active.
  Global and per-product mode changes require a Product Prices reindex; observers show an admin notice
  after saving the global setting or a product whose mode changed.
- Helper `MM_ConfigurableChildPrice_Helper_Data`:
  `isEnabled()`, `getProductMode()`, `getProductModeById()`, `preloadProductModes()`,
  `isChildPriceModeForProduct()`, `isChildPriceModeForProductId()`, `getConfigurablePriceModel()`.
  `preloadProductModes()` loads the mode of configurable products in a collection through the
  `configurablechildprice/product_mode` resource model with one query, caching absent rows as the
  default mode; the `catalog_product_collection_load_after` observer calls it only for configurable
  products whose mode attribute is not already loaded in the collection.
- Price model rewrite `catalog/product_type_configurable_price` (`MM_ConfigurableChildPrice_Model_Product_Type_Configurable_Price`):
  `isChildPriceMode()`, `getSelectedChild()`, `getChildById()`, `getChildren()`, `isChildAvailable()`,
  `UNIT_QTY` (`1.0`), `getChildPrices()`, `getFromPrice()`, `getCheapestPrice()`, `getVariantPriceMap()`, `prepareChild()`,
  `getFinalPrice()`, `getChildFinalPrice()`, `getEffectiveChildFinalPrice()`,
  `applyParentCatalogRule()`, and `isQuoteItemProduct()`.
  Display, from-price and variant price maps default to quantity `1` (`UNIT_QTY`) so quantity-1 tier
  prices match API and cart; quantity-sensitive callers pass an explicit quantity. `getCheapestPrice()`
  is the shared comparison used by `getFromPrice()` and the swatch helper: lower
  final price, then lower regular price, then lower child ID. `getVariantPriceMap()` entries also carry
  `available`, and the swatch helper prefers in-stock variants of each value, falling back to all
  variants of that value only when none is in stock.
  In child price mode `getFinalPrice()` does not dispatch `catalog_product_get_final_price` on the
  parent: the core catalog rule observer would read the rule price precomputed for the parent product
  ID instead of the selected child list price, double-applying or using the wrong base. Parent rule
  actions are applied per child by `applyParentCatalogRule()` and the child final price event still
  runs on the selected child.
  `applyParentCatalogRule()` loads active parent rule steps and end dates in one query through the
  `configurablechildprice/catalog_rule` resource model (`getRuleStepsForProduct()`), then applies them
  with the shared `configurablechildprice/parent_price_rules` service (`Service/Parent/Price/Rules.php`)
  to a child base price, returning the rule price with the earliest end date of the rules that lower it.
  The resource model also owns the batch query for the indexer (`getRuleStepsByScope()`); both methods
  return the same normalized step shape, and the configurable price indexer uses the same rule service.
  `getChildPrices()` and `getVariantPriceMap()` include the pre-rule `raw_final` alongside the
  effective `final`. Each effective child price is the lower of the child final price (special, group,
  tier and child rules) and the parent rule price computed on that child's list price, as in the core
  parent price calculation.
  The selected child is loaded fresh by ID with the
  parent store (so price, special, group and tier data are always available) and attached to the
  `simple_product` quote item option when present. On quote item options the validated product is
  reused on later calls for the same parent, store and validation context, avoiding a reload and a
  repeated eligibility check while keeping the child price data. `getChildren()` uses the core
  collection price loader for tier, group and rule rows of the children. `getChildById()` and `getSelectedChild()` validate
  storefront eligibility by default, matching `getChildren()`: the child must be enabled, have no
  required options and belong to the parent store's website. `isQuoteItemProduct()` detects quote item
  products carrying `Mage_Sales_Model_Quote_Item_Option` custom options; `getFinalPrice()` skips the
  eligibility check only in that context, so an existing cart line keeps pricing its selected child if
  the child is later disabled, unassigned or gains required options; storefront and wishlist paths
  remain strict. When a quote item has selected variant options but the child no longer resolves as a
  child of the parent, `getFinalPrice()` does not call `getFromPrice()`: the stored `simple_product`
  id is binding, so a new child with the same attributes is not used; the selected child product from
  the quote options is priced when it still exists, and the core quote validation marks the
  configuration unavailable, so the line cannot switch to another child price. `getChildren()` and
  `getChildPrices()` accept an available-only flag; `getFromPrice()`
  uses in-stock children first (falling back to all enabled children only when none is in stock) so
  out-of-stock options do not set the displayed starting price.
- `cataloginventory/stock_item` rewrite (`MM_ConfigurableChildPrice_Model_CatalogInventory_Stock_Item`):
  in child price mode on a configurable product, `getQtyIncrements()` resolves the increments of the
  selected child using the same quote item context rule as `getFinalPrice()` (none when no child is
  selected), so the core cart validation on `sales_quote_item_qty_set_after` enforces the child's
  increments instead of the parent's, and existing quote lines keep the selected child's increments if
  the child is later disabled, unassigned or gains required options. Child increments are cached per
  child id on the stock item, so the same parent instance can price different selections.
- Indexer rewrite `catalog/product_indexer_price_configurable`:
  child-mode parents are aggregated from the current index table: `price` (index list price) is the
  lowest child list price among the cheapest child final prices, `final_price` and `min_price` are the
  lowest child final price, `max_price` the highest child final price, and `tier_price` / `group_price`
  the lowest child values, preferring in-stock children when the parent has at least one in-stock child.
  Parent-mode parents run through `parent::_applyConfigurableOption()`; child-mode rows are then reset
  from the child aggregate, so the module does not copy the core option delta method. Before
  aggregation, each child aggregate price is set to the lower of its final price and the parent catalog
  rule price computed on the child list price (never on the child group price); rules that change child
  prices are written in one batched update per parent, website and customer group scope. Custom option
  maximums use the same adjusted child price and the child stock status. A parent-mode parent with no
  remaining eligible child on a website is removed from that website and group rows only. The module
  reuses the core temporary tables through `_getConfigurableOptionAggregateTable()` and
  `_getConfigurableOptionPriceTable()`.
- `catalog/product_indexer_price` rewrite adds `catalog/configurablechildprice/enabled` to
  `$_relatedConfigSettings` and `configurable_child_price_mode` to `_getDependentAttributes()`,
  so a global or per-product mode change marks Product Prices for reindexing.
- Observers, declared with `#[Maho\Config\Observer]` in `Model/Observer.php`:
  - `catalog_product_save_commit_after`: clear the mode cache for the saved product, clear the static
    price caches, clean the cache tags of its configurable parents and show an admin notice when a
    configurable product's mode changed (Product Prices reindex required).
  - `catalog_product_delete_before`: clear the mode cache for the deleted product and the static price
    caches, then clean the cache tags of its configurable parents.
  - `cataloginventory_stock_item_save_after`: clear the static price caches, clean the cache tags of
    the configurable parents of the saved stock item product, and log a Product mass-action event with
    `force_reindex_required` for the child-mode parents so Product Prices partially reindexes them after
    the Stock Status index; in manual mode the Product Prices process is marked as requiring reindex.
  - `catalog_product_collection_load_after`: preload the mode attribute for configurable products in the
    collection that do not already have it loaded.
  - `controller_action_predispatch_adminhtml_system_config_save` captures the global setting before save;
    `admin_system_config_changed_section_catalog` returns early when the setting did not change, and
    otherwise clears the mode cache and `catalog_product` cache tag and shows an admin notice that
    Product Prices must be reindexed (for both enabling and disabling).
  - `catalog_product_view_config`: replace `OptionsPrice` prices with the cheapest child price and clear
    parent tier prices in child mode.
  - `controller_action_layout_load_before` (frontend): add `configurablechildprice_product_view`
    (`product.js`) only for a child-mode configurable product view.
- Price indexer resource `Model/Resource/Product/Indexer/Price/Configurable.php` only computes the
  index rows.
- Storefront overrides:
  - `Block/Product/View/Type/Configurable`: adds `childPrices`, `fromPrice`, `labels` and zeroes option
    deltas in `getJsonConfig()`; child entries include server-rendered `tierHtml` only when the child
    has tier prices, `qtyIncrements` when the child has quantity increments and server-rendered
    `priceHtml`; `fromPrice`
    also carries `priceHtml`. Out-of-stock children are excluded from `childPrices`, matching the core
    option `products` filtering. Price box HTML is rendered from `catalog/product/price.phtml` for the
    selected child with the parent id, store, customer group and tax class, so theme markup, WEEE/FPT
    and minimal price links stay in the template.
  - When `Mage_Catalog_Helper_Data::canApplyMsrp()` is true for the parent, the configurable block
    returns the core JSON with option price deltas zeroed and, only when children have quantity
    increments, adds `childQtyIncrements` without prices, tier prices or price HTML; the product-view
    config observer adds no child options. The JS delegates prices and the MAP box to the original
    `Product.Config.reloadPrice()` and only synchronizes quantity increments from that metadata, without
    injecting child price or tier HTML. MAP on-gesture is therefore only partially supported: the core
    popup keeps the initial core-rendered price and is not updated to the selected variant price;
    the other MAP modes are unaffected.
  - `Block/Catalog/Product/Price`: renders the core price box with the cheapest available child price.
    In listing collections it uses the `price` and `final_price` already provided by the price index and
    falls back to the live cheapest available child only when those index values are absent; it clears
    inherited `minimal_price`, `tier_price` and `group_price` on the clone in both branches, and returns
    an empty tier price block for the parent in child mode, matching both the configured product view
    tier template and the core default template. When the product carries a selected child in
    its custom options, as on the wishlist page, sidebar and shared wishlist, it renders that child's
    regular price and the configured final price (including parent custom options and rules) instead of
    the child "from" price.
  - Quantity increments: the core `cataloginventory/qtyincrements` block renders the increments message
    through the stock item rewrite. The JS identifies the server-rendered message inside the product
    form's `.add-to-cart-wrapper .product-pricing` container and adds the
    `.configurablechildprice-qty-increments` marker at runtime; when no child increments are known the
    server output stays empty and the JS creates the notice on selection.
  - `public/js/configurablechildprice/product.js`: wraps `Product.Config.prototype.reloadPrice`,
    selects the child from the chosen option values, updates `OptionsPrice`, replaces the price box with
    the server-rendered `priceHtml`, swaps the child tier price HTML, and on a selected child with
    increments updates the quantity inputs' `step`, `min` and `data-qty-increments` attributes of
    `#product_addtocart_form` only, adjusts an invalid quantity to a multiple, and shows the localized
    increments notice. When increments are cleared, the original quantity input attributes are restored.
    It remembers the shopper's preferred quantity (typing in the quantity field) and restores it when
    switching to a child without increments, while keeping a typed value that is already valid, for any
    positive increment. A complete selection that resolves to no allowed child falls back to the
    `From` price instead of keeping a stale price from the previous selection. It also recalculates
    percent custom-option labels in select controls, including tax display variants. It wraps
    `Product.ConfigurableSwatches.prototype.setStockStatus` to preserve the availability label markup
    (`.label` and `.value` spans) and update the value text between the localized in-stock and
    out-of-stock labels, since the core swatch script replaces the whole element text only on
    out-of-stock and then cannot restore the in-stock text.
  - `Helper/ConfigurableSwatches/ListPrice`: writes swatch price deltas relative to the cheapest child,
    choosing in-stock variants for each attribute value when available and using the shared
    `getCheapestPrice()` comparison.
  - `Block/StructuredData/Jsonld/Product`: uses effective child final prices for variant offers and
    aggregate prices, applies the parent tax class to variant offers and collected prices, and sets
    variant `priceValidUntil` to the parent catalog rule end date when the rule is the effective price
    (falling back to the standard 30-day date when the rule has no end date), otherwise to the child
    special-price validity. It overrides `_getVariantProducts()` to include child special dates in
    child mode and delegates to the core builder in parent mode.
  - `Model/Api/Observer`: observes `api_product_dto_build` and rewrites the main DTO price fields
    (`price`, `finalPrice`, `minimalPrice`, `specialPrice`, special dates, `tierPrices`,
    `referencePrice`, `discountPercent`) and `variants[*].price` / `variants[*].referencePrice` from the
    effective child prices when the parent is in child price mode. Listing responses get the main
    product prices only; detail responses also get variant prices. Final prices come from the core
    calculation with the selected child attributes, parent catalog rules and the API customer group.
    The main `minimalPrice` keeps the core indexed minimum (required custom options and tier prices)
    and falls back to the child final price only when the core provided none. When Price History
    override is active, the main `referencePrice` and `discountPercent` use the Price History reference
    of the parent; variants announce no reduction because child history is not a reliable variant
    history once parent catalog rules apply. Parent mode is left unchanged.
- Feed Manager mapper rewrite:
  - `feedmanager/mapper` is rewritten to `MM_ConfigurableChildPrice_Model_FeedManager_Mapper`.
    Core resolves the mapper through `Mage::getModel('feedmanager/mapper', $feed)` in the feed
    generator, batch generator, field discovery (`Feed_Fields`) and the admin CSV, JSON and XML
    preview actions, so generated feeds, batch generation and previews all use the module mapper.
  - `Model/FeedManager/Mapper` extends `Maho_FeedManager_Model_Mapper` and overrides protected
    `_getVariantPrices()`: in child price mode it returns the selected child's final price (with parent
    catalog rules applied), special price, special dates and the internal `catalog_price` key with the
    child list price used by `_withVariantPrices()` for dynamic rules, caching child price data per
    parent. Under Price History override variants announce no reduction, so `regular_price` equals the
    child final price while the internal `catalog_price` key keeps the child list price for dynamic
    rules; with native prices `regular_price` is the child list price. No per-variant Price History
    reference is loaded, avoiding N+1 queries. In parent mode it delegates to
    `parent::_getVariantPrices()`. Both `_applyVariantPrices()` and `_withVariantPrices()` use this method,
    so dynamic rules see the child prices too. When a child is missing from the loaded map, the fallback
    uses `getChildById()` with eligibility checks and leaves the variant to the parent implementation when
    the child is not eligible.
- Content Negotiation observer:
  - `Model/ContentNegotiation/Observer` observes `catalog_controller_product_init_after`: on markdown
    requests for child-mode configurable products it sets the product final price and the crossed-out
    data used by the core summary (main product Price History reference when override is active, no
    reduction when hidden), so the summary does not combine the child final price with the parent
    regular price.
  - `Model/ContentNegotiation/Observer` observes `contentnegotiation_product_variants_build`, dispatched
    by `Maho_ContentNegotiation_Model_Renderer_Product::variantTable()` after the core builds the default
    variant rows. Core support was merged via [MahoCommerce/maho#2162](https://github.com/MahoCommerce/maho/pull/2162)
    in `0b3c8d0ef`.
  - In child price mode for a configurable product, the observer replaces the `price` of every variant
    row matched by child product ID with the child final price from `getVariantPriceMap()` with parent
    catalog rules applied. Rows with `child` null, parent mode and non-configurable products keep the
    core defaults. The core still renders the table, formats prices with `displayPrice()`/`formatPrice()`,
    escapes cells and caches the document; there is no renderer rewrite. Variants under Price History
    override announce no reduction; the product view block hides variant old prices and the listing price
    block hides the card old price under override, so swatch price deltas cannot mix historical and list
    prices.
- Feed Manager core support: upstream PR [MahoCommerce/maho#2161](https://github.com/MahoCommerce/maho/pull/2161)
  was merged in `388d75c14`. The package uses only the `feedmanager/mapper` rewrite; the former
  `feedmanager/generator` and `feedmanager/generator_batch` overrides were removed. Keep the core
  version aligned with that commit or later so field discovery, previews, batch and generation keep
  resolving the mapper through the model factory.
- Broader Content Negotiation core follow-up: a wider refactor can still move variant price calculation
  to one public method on the configurable price model and route Feed Manager,
  `Maho_ContentNegotiation_Model_Renderer_Product` and the product API through it, removing the need
  for the Content Negotiation observer and API observer overrides in this package.
