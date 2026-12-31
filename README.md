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

## Requirements

- PHP >= 8.5
- Maho Commerce 27.1 or later (uses the Feed Manager mapper factory and Content Negotiation product variants hooks). Composer refuses older Maho versions.

## Installation

```bash
composer require empiricompany/maho-configurable-child-price
./maho migrate
./maho cache:flush
```

## Configuration

Open **System > Configuration > Catalog > Configurable Child Price**:

- **Use Child Product Price** (`catalog/configurablechildprice/enabled`), default off, default scope only.
  Turning it on changes every configurable product that uses the global setting.
  The field shows the reindex warning; after changing it, reindex **Product Prices**.

Each configurable product has a **Configurable Child Price Mode** attribute in the **Prices** group:

- **Use Global Setting** (default): follow `catalog/configurablechildprice/enabled`.
- **Child Product Price**: always use the selected child price.
- **Parent Price with Option Deltas**: always use the parent price plus option deltas.

### Parent price mirror

Some modules read the Price and Special Price attributes of the parent product, for example product label rules. In child price mode the module mirrors the cheapest available child "From" price on each configurable parent, per website and for the guest customer group:

- **Price** becomes the child list price.
- **Special Price** becomes the child final price when it is lower than its list price; otherwise it stays empty.
- **Special From Date** and **Special To Date** on the parent are cleared.
- If no enabled child exists, the parent mirrors Price `0` and an empty Special Price.

The mirror is updated when a child or parent is saved, when a child stock item changes, when Product Prices is reindexed, and when the global setting is switched on. There is no background cron job: sync runs only on these actions. With global price scope a single mirrored summary is written on the default or first assigned website; with website price scope each website receives its own summary and the default scope keeps the first website summary.

The mirrored values are a display summary for modules that read parent attributes. Cart and product page prices still use the selected child, including its tier prices, customer group price and catalog price rules. Switching to **Parent Price with Option Deltas** or turning the global setting off leaves the last mirrored values as the starting parent values; the module does not store or restore a previous parent price.

### Admin price fields

While the effective mode of the product is child price (**Child Product Price**, or **Use Global Setting** with the global setting on), the admin product edit page disables the parent **Price**, **Special Price**, **Special From Date**, **Special To Date**, **Tier Price** and **Group Price** fields.
Tier and group price rows are not mirrored and are not cleared: they remain available when switching back to parent price mode. The fields become editable again when the product uses **Parent Price with Option Deltas**.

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

## Reindexing

The price index stores the lowest child list price among the children with the lowest final price, the lowest and highest child final prices, and the lowest child tier and group prices on the parent row.
Child saves, parent saves, import and mass actions update the parent row. A change to the global setting marks **Product Prices** for reindexing.
Run **System > Index Management > Product Prices** or `./maho index:reindex catalog_product_price` after changing the global setting.

## Development

This module ships with the standard Maho CI gates:

- **Pest** - `vendor/bin/pest`
- **JavaScript tests** - `node --test tests/js/configurable-child-price.test.mjs`
- **PHPStan** (level 8) - `vendor/bin/phpstan analyze`
- **Rector** (dry-run) - `vendor/bin/rector --dry-run`
- **PHP CS Fixer** (dry-run) - `vendor/bin/php-cs-fixer fix --dry-run`
- **PHP / XML syntax checks** - automatic on CI

Run `composer install` and execute any of the above locally before pushing.
`composer test:js` runs the JavaScript tests, and `composer test:db` installs a throwaway SQLite store and runs the integration suite (module installation, pricing, mirror, API, feed and structured data). The CI workflow runs both suites on PHP 8.5 with SQLite.
