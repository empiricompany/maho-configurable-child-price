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
  After saving a new value, on or off, reindex **Product Prices**; an admin notice also reminds to reindex.

## Per-product override

Every configurable product has a **Configurable Child Price Mode** attribute in the **Prices** group of its product edit page.
The attribute is global and accepts three values:

- **Use Global Setting**: follow the global **Use Child Product Price** setting.
- **Child Product Price**: always use the selected child product price.
- **Parent Price with Option Deltas**: always use the parent price plus the option price differences, even when the global setting is on.

The attribute note reminds that changing the mode requires reindexing **Product Prices**.

Saving a product whose mode changed marks **Product Prices** for reindexing and shows an admin notice.

## Parent price attributes

In child price mode the module never changes the parent **Price**, **Special Price**, **Special From Date**, **Special To Date**, **Tier Price** or **Group Price** attributes. They stay available for the parent price mode and are editable in the admin product page.

The parent attributes are ignored for storefront, cart, index and API prices while the product is in child price mode. Modules that read the parent raw price attributes directly, such as label rules or custom code, see the parent configured price, not the selected child price; they should use the product final price or the configurable price model instead.

Changing the global setting or the per-product **Configurable Child Price Mode** requires reindexing **Product Prices**. After saving the global setting or a product whose mode changed, the admin shows a notice reminding to reindex. No reindex runs automatically and parent price attributes are never rewritten by the module.

## Prices, tiers and discounts

In child price mode the price of a configurable product on a product page or in a list comes from the cheapest available child while no option is selected.
After the shopper selects all options the page shows the price of that child.

- **Price**, **Special Price**, **Group Price**, **Tier Price** and catalog price rules go on the child product.
- Tier prices use the quantity of the selected variant line.
- The parent can still have catalog price rules; their actions apply to the child list price, as they apply to the parent list price in the default mode, and the lower of the child final price and that rule price is charged.
- Custom options on the parent are added to the child price.
- The product page keeps the parent and child order lines unchanged, and the invoice shows the line of the parent.

## Stock and quantity increments

Out-of-stock child options follow the store setting **Display Out of Stock Products**: when out-of-stock products are hidden, their options are not offered and the starting price uses the cheapest in-stock child. When out-of-stock products are shown, the option is still not selectable.

In child price mode quantity increments come from the selected child, not from the configurable parent.
When the selected child has **Enable Qty Increments** set with **Qty Increments** 2, the product page shows the increments message, updates the quantity field step and minimum, and sets the default quantity to a valid multiple. Switching to a child without increments restores the quantity the shopper had before the automatic adjustment, keeping a value the shopper typed themselves. The cart accepts only quantities that are multiples of 2; the parent increments setting is ignored in this mode.

When the global setting and every product override are back to the parent price mode, the storefront and the price index behave as before.

## Reindexing

The price index stores the lowest child list price among the children with the lowest final price, the lowest and highest child final prices, and the lowest child tier and group prices on the parent row.
Child saves, parent saves, import and mass actions update the parent row. A change to the global setting or to a product mode marks **Product Prices** for reindexing.
Run **System > Index Management > Product Prices** or `./maho index:reindex catalog_product_price` after changing the global setting or a product mode.

See the developer page for the technical details.
