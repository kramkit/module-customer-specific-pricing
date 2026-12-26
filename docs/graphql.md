# Customer prices in GraphQL

The queries include active shared lists assigned to the authenticated customer. The result exposes only the winning offer, with no revision ID, agreement ID, assignments or internal reference.

Send a POST to the Magento `/graphql` endpoint with a customer bearer token in the `Authorization` header and the intended store view code in the `Store` header. Use HTTPS. The account comes from the token. Guests, Admin tokens and integration identities cannot request a buyer's prices.

```graphql
query MyPrices($items: [String!]!, $qty: Float) {
  customerSpecificPrices(skus: $items, quantity: $qty) {
    sku
    quantity
    unit_price
    currency
    includes_tax
  }
}
```

Example variables

```json
{"items":["EXAMPLE-SIMPLE","EXAMPLE-VIRTUAL"],"qty":6}
```

Example result for one discounted item

```json
{
  "data": {
    "customerSpecificPrices": [
      {"sku":"EXAMPLE-SIMPLE","quantity":6,"unit_price":21,"currency":"EUR","includes_tax":false}
    ]
  }
}
```

- Request 1–50 distinct, exact, case-sensitive SKUs up to 64 characters each. Quantity defaults to one, must be positive and below 100,000,000, and can have up to four fractional digits. Each SKU uses that quantity.
- Results follow the requested order. Only visible, saleable, eligible standalone items with a winning agreement are returned. A missing SKU, hidden child, restricted product, disabled scope or lower native price produces no row for that item. Keep the native amount for missing rows.
- `unit_price` is the base-currency amount before cart discounts. `includes_tax` describes the catalog input tax basis. Apply the store's currency and tax display rules separately. The final payable amount comes from the cart.
- Responses omit agreement IDs, references and buyer details. Keep results out of shared caches and analytics. Clear local values on logout, account change, store switch and failed requests. Refresh prices when quantity changes.

## Selected configurable variant

Use the exact parent and selected child SKUs with the same customer token and store headers.

```graphql
query SelectedVariantPrice($parent: String!, $variant: String!, $qty: Float) {
  customerSpecificVariantPrice(parent_sku: $parent, variant_sku: $variant, quantity: $qty) {
    sku
    quantity
    unit_price
    currency
    includes_tax
  }
}
```

Example variables

```json
{"parent":"EXAMPLE-CONFIGURABLE","variant":"EXAMPLE-CHILD","qty":6}
```

The nullable result identifies the child SKU and uses the same website base currency, tax basis and quantity limits as the standalone query. The parent must be an accessible, saleable configurable with no custom options, and the child must be linked to it and satisfy the pricing eligibility and visibility checks. The parent and child must belong to the current website. A missing or case-mismatched SKU, unrelated parent, protected price, restricted product or absence of a winning agreement returns null. Keep the native selected-variant price when the result is null. A hidden child cannot be queried through the standalone field. The field is non-cacheable and requires an authenticated customer.

## My Prices book

`customerPriceBook` is an independent, non-cacheable customer query for the enabled My Prices feature. It uses the token's customer account and the current store's account scope, catalog eligibility and winning-price checks. No customer ID or other buyer selector is accepted. Guests, administrator tokens and integration tokens are rejected. Existing price queries retain their contracts.

```graphql
query MyPriceBook($qty: String = "1", $sku: String = "", $after: ID = "0") {
  customerPriceBook(quantity: $qty, sku: $sku, after: $after, page_size: 20) {
    quantity
    currency
    includes_tax
    next_after
    items {
      sku
      name
      quantity
      unit_price
      ends_at
      breaks { quantity unit_price }
    }
  }
}
```

- `quantity` is a decimal string, positive and below 100,000,000 with at most four fractional digits. The default is `"1"`. Returned quantities are normalized decimal strings, avoiding floating-point quantity rounding.
- `sku` is an optional exact, case-sensitive SKU up to 64 Unicode characters without control characters. An empty string requests all eligible products.
- `page_size` is 1–20 and defaults to 20. `after` defaults to `"0"` and accepts a canonical unsigned decimal cursor up to `"4294967295"`. Results follow stable ascending product order. Pass the returned `next_after` unchanged to continue. A null cursor means the end. The cursor uses the last visible product ID, with no customer or agreement information. Changes in prices, eligibility or the catalog between requests mean pages are not a snapshot.
- Items may have a null `unit_price` when only a higher quantity has a winning offer. `breaks` contains winning higher quantity thresholds and their base amounts. `ends_at` is a UTC timestamp for the current winning amount or null. Each higher tier can have a different end date.
- Amounts use the website base currency and catalog input tax basis shown on the page, before cart discounts. The cart determines final payable totals. Restricted and ineligible products are omitted. A disabled My Prices feature, inaccessible store account or invalid option returns a safe error.
- Each item exposes its SKU, name, quantity, current amount, winning higher thresholds, current expiry and variant labels when applicable. The envelope adds currency, tax basis and the next cursor. The response excludes product models, customer details, agreement IDs and internal references. Keep this response out of shared caches and clear local copies on logout, account change or store switch.

## Negotiated variants in the price book

Supply an exact `parent_sku` to `customerPriceBook` to select the child offers of one configurable product. Both My Prices and quick order must be enabled. This mode uses the authenticated customer and follows the same checks as [Find negotiated variants](my-prices.md#find-negotiated-variants).

```graphql
query BuyerVariants($parent: String!, $child: String = "", $next: ID = "0") {
  customerPriceBook(parent_sku: $parent, sku: $child, quantity: "2", after: $next, page_size: 20) {
    currency
    includes_tax
    next_after
    items {
      sku
      name
      variant_options { label value }
      quantity
      unit_price
      ends_at
      breaks { quantity unit_price }
    }
  }
}
```

Use an exact child SKU in `sku` to restrict the result to that selection. The filter applies before paging. A missing, inaccessible or unrelated parent cannot return a child offer. Only eligible selections with a current or higher winning tier appear. Labels use store values and never expose internal option IDs. Use the SKU pair as the selection identity. Clear the cursor when any filter changes. Each page can scan up to 500 candidates, so use the exact child filter when a large catalog has many exclusions.

Omitting `parent_sku` or passing an empty string keeps the existing standalone search. Standalone items have an empty `variant_options` list. The single-variant `customerSpecificVariantPrice` query remains available independently of the quick order feature.

## Storefront CSV download

The authenticated account's My Prices page posts to `kramkitpricing/account/export` with a valid Magento `form_key` in the POST body and the page's `sku`, `qty` and `after` values. By default the response exports the current page of up to 20 products. Pass `scope=all` to restart from the first matching item at the chosen quantity, with a maximum of 1,000 products and 10,000 data records. A larger request fails before returning any CSV. The same eligibility and account checks apply to both options. The buyer identity always comes from the session. GET requests and invalid form keys are rejected. Success and error responses send private, no-store headers.

The UTF-8 CSV has `sku,name,kind,quantity,unit_price,currency,includes_tax,ends_at` columns. Each product has a `current` row. A blank amount means that only a higher tier wins. Its higher winning thresholds are separate `tier` rows. Quantities retain normalized decimal strings and amounts use four decimal places. Currency and catalog input tax basis accompany every row. Only the current amount has an expiry value. Fields that could be spreadsheet formulas, including formulas following whitespace, receive an apostrophe prefix. The download is created in memory and writes no persistent file.
