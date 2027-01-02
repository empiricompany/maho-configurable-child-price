<!--
SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
SPDX-License-Identifier: OSL-3.0
-->

# Maho Configurable Child Price

![Maho Commerce](https://img.shields.io/badge/Maho_Commerce-module-orange)
![License](https://img.shields.io/badge/license-OSL--3.0-blue)
![PHP](https://img.shields.io/badge/php-%3E%3D8.5-8892BF)
![PHPStan Level](https://img.shields.io/badge/PHPStan-level%208-brightgreen)

Prices a configurable product from its selected child product instead of the parent price plus option deltas.
The behavior is controlled by a global setting (off by default) and can be overridden per configurable product.
It includes the full child price chain: regular price, special price with dates, customer group price, tier prices and catalog price rules.

The parent product price and option price differences are ignored in child price mode.
The order, invoice and credit memo lines stay the same: the configurable parent is the priced line and the child line is zero.
The tax class is the parent tax class.

## Features

- Global setting with per-product override: `Use Global Setting`, `Child Product Price`, `Parent Price with Option Deltas`.
- Full child price chain: regular price, special price with dates, customer group price, tier prices and catalog price rules.
- Storefront: selected child price on the product page, cheapest available child price in listings, tier prices, custom option prices and quantity increments.
- Cart and orders: the parent stays the priced line, the selected child is stored as `simple_product`; invoice and credit memo keep the same lines.
- Core components: Product Prices index, Catalog Price Rules, Catalog Inventory, Tax, Product API, Configurable Swatches, Structured Data JSON-LD, Price History and Feed Manager; Content Negotiation for Markdown product pages.
- Price History / EU Omnibus: the main product crossed-out price uses the recorded reference price; under override, configurable variants and listing cards do not announce reductions because parent catalog rules make child history not a reliable variant history; native regular prices remain when override is off or report-only. The price index feeds both parent and variant history.

## Requirements

- PHP >= 8.5
- Maho Commerce 27.1 or later. Composer refuses older Maho versions.
- Optional core modules, only needed for their integration: Mage_ConfigurableSwatches, Maho_StructuredData, Maho_PriceHistory, Maho_FeedManager, Maho_ContentNegotiation. The package works without them and the related hooks stay inactive.

## Installation

```bash
composer require empiricompany/maho-configurable-child-price
./maho migrate
./maho cache:flush
```

See the [user guide](app/code/community/MM/ConfigurableChildPrice/docs/user/child-price-mode.md) and the [developer notes](app/code/community/MM/ConfigurableChildPrice/docs/developer/configurable-child-price.md).

## Configuration

Open **System > Configuration > Catalog > Configurable Child Price**:

- **Use Child Product Price** (`catalog/configurablechildprice/enabled`), default off, default scope only.
  Turning it on or off changes every configurable product that uses the global setting.
  The field shows the reindex warning; see [Reindexing](#reindexing).

Each configurable product has a **Configurable Child Price Mode** attribute in the **Prices** group:

- **Use Global Setting** (default): follow `catalog/configurablechildprice/enabled`.
- **Child Product Price**: always use the selected child price.
- **Parent Price with Option Deltas**: always use the parent price plus option deltas.

The attribute note reminds that changing the mode requires reindexing **Product Prices**.

### Parent price attributes

In child price mode the module never changes the parent **Price**, **Special Price**, **Special From Date**, **Special To Date**, **Tier Price** or **Group Price** attributes. They stay available for the parent price mode and are editable in the admin product page.

The parent attributes are ignored for storefront, cart, index and API prices while the product is in child price mode. Modules that read the parent raw price attributes directly, such as label rules or custom code, see the parent's configured price, not the selected child price; they should use the product final price or the configurable price model instead.

## Storefront behavior

- **Product page**: after the shopper selects all options, the price box shows the selected child price. Tier prices, custom option price differences, quantity increments and availability follow that child. When the selection is incomplete or resolves to no allowed child, the page falls back to the cheapest available child price instead of keeping a stale price.
- **Product listing**: the price is the cheapest available child price from the price index.
- **Swatches in listing**: the price changes when a swatch is selected only when the core **Configurable Swatches** module is enabled with **Dynamic Price Change for Swatches in Product Listing**. Without that option the swatch changes the image and selection only.
- **Availability**: out-of-stock children follow **Display Out of Stock Products**; when listings use dynamic swatches, each swatch value uses the cheapest in-stock child for that value when one exists.

## Prices, tiers and discounts

In child price mode the price of a configurable product on a product page or in a list comes from the cheapest available child while no option is selected. After the shopper selects all options the page shows the price of that child.

- **Price**, **Special Price**, **Group Price**, **Tier Price** and catalog price rules go on the child product.
- Tier prices use the quantity of the selected variant line.
- The parent can still have catalog price rules; their actions apply to the child list price, as they apply to the parent list price in the default mode, and the lower of the child final price and that rule price is charged.
- Custom options on the parent are added to the child price.

## Stock and quantity increments

Out-of-stock child options follow the store setting **Display Out of Stock Products**: when out-of-stock products are hidden, their options are not offered and the starting price uses the cheapest in-stock child. When out-of-stock products are shown, the option is still not selectable.

In child price mode quantity increments come from the selected child, not from the configurable parent.
When the selected child has **Enable Qty Increments** set with **Qty Increments** 2, the product page shows the increments message, updates the quantity field step and minimum, and sets the default quantity to a valid multiple. Switching to a child without increments restores the quantity the shopper had before the automatic adjustment, keeping a value the shopper typed themselves, and restores the original quantity field attributes. The cart accepts only quantities that are multiples of 2; the parent increments setting is ignored in this mode.

When the global setting and every product override are back to the parent price mode, the storefront and the price index behave as before.

## Core components and integrations

The module builds on these core components:

- **Product Prices index**: stores the configurable parent price from the cheapest available child and feeds listings, swatches and filters. Changing the global setting or a product mode requires reindexing Product Prices.
- **Catalog Price Rules**: child catalog rules work as in core; catalog rules attached to the parent have their actions applied to the child list price.
- **Catalog Inventory**: the selected child stock and quantity increments drive availability, quantity step and cart validation in child price mode.
- **Tax**: child prices, tier prices and JSON-LD variant offers use the parent tax class and core tax display settings.
- **Product API**: core product API DTO; in child price mode the main product price fields and the variant `price` use the child prices, while the final price keeps the core calculation with the selected child attributes and API customer group; the main `minimalPrice` keeps the core indexed minimum including required custom options, and when Price History override is active the main `referencePrice` and `discountPercent` use its reference while variants announce no reduction.
- **Minimum Advertised Price (MAP)**: partial support. When the core MAP applies to a configurable product, the module does not inject child price or tier HTML; core MAP rules decide when the price can be shown, while child quantity increments are still synchronized. In MAP on-gesture mode the core popup keeps the initial price rendered by the core and is not updated to the selected variant price; the other MAP modes are unaffected.
- **Price History** (`Maho_PriceHistory`): the EU Omnibus price history module that records prices per website and customer group and crosses out the lowest price of the previous period instead of the regular price. The module uses the main product crossed-out price in the product page price box and API reference, keeps parent and variant history fed through the price index, and hides variant and listing-card reductions under override; with native prices the variant old price follows the child list price.
- **Configurable Swatches** (`Mage_ConfigurableSwatches`): shows color or image swatches for configurable options. Product page swatch selection uses child prices; in product listings selecting a swatch updates the price only with **Dynamic Price Change for Swatches in Product Listing** enabled, using the cheapest in-stock child for each value.
- **Structured Data JSON-LD** (`Maho_StructuredData`): generates schema.org rich-result data for search engines. Variant offers and aggregate prices use the effective child final price, parent tax class and child/parent rule validity.
- **Feed Manager** (`Maho_FeedManager`): exports the catalog to shopping channels and marketplaces such as Google Shopping, Facebook, Pinterest or regional platforms in XML, CSV and JSON. Feed variant rows use the child final price with parent catalog rules, special price and special dates in generated feeds, batch generation and previews; under Price History override they announce no reduction (`regular_price` equals the final price), while with native prices the regular price is the child list price.
- **Content Negotiation** (`Maho_ContentNegotiation`): serves Markdown versions of store pages to AI agents and crawlers. In the Markdown product summary and variant table, prices use the child final price with parent catalog rules applied; the main crossed-out price follows Price History when override is active (hidden when no reference exists) and the native regular price when override is inactive.

Optional integrations activate only when the related core module is installed and enabled; the package has no hard dependency on them. The Product API hook is part of the core API area.

## Reindexing

Child saves, parent saves, import and mass actions update the price index through the normal product price indexer. Saving a stock item queues a partial **Product Prices** reindex for the child-mode configurable parents, processed after the Stock Status index; in real-time mode the parent index row is updated, while in manual mode the indexer is marked as requiring reindex. Changing the global setting or a product's **Configurable Child Price Mode** changes every configurable product that uses that mode and requires reindexing **Product Prices**.

The index is marked as requiring reindexing through its config and attribute dependencies, and the admin shows a notice after saving the global setting or a product whose mode changed. Mode changes do not trigger a reindex automatically. Run **System > Index Management > Product Prices** or `./maho index:reindex catalog_product_price` after changing the global setting or a product's **Configurable Child Price Mode**.

The index technical details are in the [developer notes](app/code/community/MM/ConfigurableChildPrice/docs/developer/configurable-child-price.md).

## Development

This module ships with the standard Maho CI gates:

- **Pest** - `vendor/bin/pest`
- **JavaScript tests** - `node --test tests/js/configurable-child-price.test.mjs`
- **PHPStan** (level 8) - `vendor/bin/phpstan analyze`
- **Rector** (dry-run, PHP and phtml) - `vendor/bin/rector --dry-run`
- **PHP CS Fixer** (dry-run) - `vendor/bin/php-cs-fixer fix --dry-run`
- **PHP CS Fixer for phtml** - `vendor/bin/php-cs-fixer fix --config=.php-cs-fixer.phtml.php --dry-run --diff`
- **PHP / XML syntax checks** - automatic on CI

Run `composer install` and execute any of the above locally before pushing.
`composer test:js` runs the JavaScript tests, and `composer test:db` installs a throwaway SQLite store and runs the integration suite (module installation, pricing, swatches, API, feed, content negotiation and structured data). The CI workflow runs both suites on PHP 8.5 with SQLite.
