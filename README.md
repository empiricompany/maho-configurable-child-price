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
In child price mode, out-of-stock child options follow the store setting about showing out-of-stock products, the starting price comes from the cheapest available child, and quantity increments come from the selected child (shown on the product page and enforced in the cart).

## Requirements

- PHP >= 8.5
- Maho Commerce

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

The order, invoice and credit memo lines stay the same: the configurable parent is the priced line and the child line is zero.
The tax class is the parent tax class.
See `docs/user/child-price-mode.md` for the merchant guide and `docs/developer/configurable-child-price.md` for the technical notes.

## Known gaps

These consumers still read option price deltas until the core refactor is applied:

- Feed Manager feeds (`Maho_FeedManager_Model_Mapper`).
- Content Negotiation markdown product renderer variant table.
- Catalog product API variant prices (`Mage_Catalog_Api_ProductProvider`).

## Development

This module ships with the standard Maho CI gates:

- **Pest** - `vendor/bin/pest`
- **PHPStan** (level 8) - `vendor/bin/phpstan analyze`
- **Rector** (dry-run) - `vendor/bin/rector --dry-run`
- **PHP CS Fixer** (dry-run) - `vendor/bin/php-cs-fixer fix --dry-run`
- **PHP / XML syntax checks** - automatic on CI

Run `composer install` and execute any of the above locally before pushing.
