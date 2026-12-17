---
description: Price configurable products from the selected child product, with a global setting and a per-product override.
---

<!--
SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
SPDX-License-Identifier: OSL-3.0
-->


# Configurable child price mode

By default a configurable product shows and charges the price of the parent product plus the price differences of the selected options.
The **Configurable Child Price** module can instead use the price of the selected child product, including its special price, customer group price, tier prices and catalog price rules.

The parent product and the option price differences are ignored in child price mode.
The order, invoice and credit memo lines do not change: the configurable parent stays the priced line and the child line stays at zero.
The tax class is the tax class of the parent product.

## Global setting

Open **System > Configuration > Catalog > Configurable Child Price**.

- **Use Child Product Price** (`catalog/configurablechildprice/enabled`): off by default.
  This setting applies only to the default scope.
  Turn it on to use the child product price for every configurable product whose **Configurable Child Price Mode** is **Use Global Setting**.
- The field carries a warning because changing it changes every configurable product that uses the global setting.
  After saving a new value, reindex **Product Prices**.

## Per-product override

Every configurable product has a **Configurable Child Price Mode** attribute in the **Prices** group of its product edit page.
The attribute is global and accepts three values:

- **Use Global Setting**: follow the global **Use Child Product Price** setting.
- **Child Product Price**: always use the selected child product price.
- **Parent Price with Option Deltas**: always use the parent price plus the option price differences, even when the global setting is on.

Saving a product whose mode changed marks **Product Prices** for reindexing.

## Prices, tiers and discounts

In child price mode the price of a configurable product on a product page or in a list comes from the cheapest available child while no option is selected.
After the shopper selects all options the page shows the price of that child.

- **Price**, **Special Price**, **Group Price**, **Tier Price** and catalog price rules go on the child product.
- Tier prices use the quantity of the selected variant line.
- The parent can still have catalog price rules; they apply to the child price with the lower of the two prices, as in the default mode.
- Custom options on the parent are added to the child price.
- The product page keeps the parent and child order lines unchanged, and the invoice shows the line of the parent.

## Stock and quantity increments

Out-of-stock child options follow the store setting **Display Out of Stock Products**: when out-of-stock products are hidden, their options are not offered and the starting price uses the cheapest in-stock child. When out-of-stock products are shown, the option is still not selectable.

In child price mode quantity increments come from the selected child, not from the configurable parent.
When the selected child has **Enable Qty Increments** set with **Qty Increments** 2, the product page shows the increments message, updates the quantity field step and minimum, and sets the default quantity to a valid multiple. Switching to a child without increments restores the quantity the shopper had before the automatic adjustment, keeping a value the shopper typed themselves. The cart accepts only quantities that are multiples of 2; the parent increments setting is ignored in this mode.

When the global setting and every product override are back to the parent price mode, the storefront and the price index behave as before.

## Reindexing

The price index stores the lowest child list price, the lowest and highest child final prices, and the lowest child tier and group prices on the parent row.
Child saves, parent saves, import and mass actions update the parent row. A change to the global setting marks **Product Prices** for reindexing.
Run **System > Index Management > Product Prices** or `./maho index:reindex catalog_product_price` after changing the global setting.

## Known gaps

These consumers still read the option price differences until the core refactor is applied in the upstream project:

- Feed Manager feeds.
- The Content Negotiation markdown product renderer variant table.
- The catalog product API variant prices.

See the developer page for details.
