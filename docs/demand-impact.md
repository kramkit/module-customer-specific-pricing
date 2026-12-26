# Estimate the impact of a shared price list

Before approving a [shared price list](price-lists.md), open the pending revision in **Catalog → Shared Price Lists** and find **Demand impact**. Choose a store view on the same website with the same base currency. Both previews require **View Shared Price Lists** and **View Customer-Specific Pricing**. **Recent orders** also requires the Magento Orders permission.

## Use sample demand

Paste a UTF-8 CSV with this header and 1 to 100 data rows, up to 32 KiB. Choose **Preview sample demand**.

```csv
customer_id,sku,qty,occurrences
123,ITEM-001,6,2
124,ITEM-002,5,3
```

Use customer IDs and exact SKUs from the active or pending revision. Preserve case and spaces. Use double quotes around fields containing commas and double any embedded quotes. Each purchase must occupy one line. Use a positive quantity with up to eight whole and four fractional digits. The occurrence count is a whole number from 1 to 999999999. Combine repeated customer, SKU and quantity combinations into one row. Keep different quantities separate.

Two purchases of six use the six-unit price twice. They cannot qualify for a ten-unit break. A malformed row or a purchase that cannot be priced stops the entire preview. The sample is sent in the form body and can be edited for another preview. It is never saved as a price, list or order.

The preview reads catalog products together in the selected store and looks up active agreements once per distinct buyer. Each buyer, exact SKU and quantity gets its own price calculation. Results are scoped to this preview. Reopen a stale review if either revision changes during the calculation.

## Use recent orders

Choose the last 7, 30 or 90 days and select **Preview recent orders**. The window ends at the evaluation time in UTC. The preview selects the latest 100 qualifying lines placed in that store view. A notice appears if older matches were left out. It then combines lines with the same customer, exact SKU and net quantity.

- Qualifying lines include standalone simple or virtual products and the selected simple or virtual variant of a configurable product. The registered buyer, product ID and exact SKU must match together in the current or pending revision. Configurable purchases use the variant’s product ID and SKU and count once.
- Each standalone line uses ordered quantity less canceled quantity. Configurable purchases use the parent’s ordered quantity and subtract the larger canceled quantity recorded on the parent or variant. Canceled orders, future dates, lines with no remaining quantity, guests and bundles are excluded. Refunds and returns do not reduce this measure of demand.
- The preview uses current catalog and agreement prices for the historical quantities. It ignores original paid prices, tax adjustments, shipping and cart incentives. No order identifiers or contact details appear in the preview.

## Read the decision

The result compares current prices with prices after replacing the active revision now. Both calculations include other active lists, individual agreements, quantity breaks and the buyer’s current Magento final price. If pricing is disabled in the selected store view, the preview assumes it is enabled. A stale revision requires a fresh review.

Each row shows its winning sources, unit prices and signed change across all occurrences. For each side, multiply the unit price by the quantity and number of occurrences, then round the row amount half up to four decimals in website base currency. The change equals the sum after publication minus the sum before publication.

| Buyer | Demand | Unit price before → after | Change |
|---|---|---|---|
| 123 | 2 × 6 | €19 → €21 | +€24 |
| 124 | 3 × 5 | €25 → €22 | −€45 |

The sample covers 27 units and changes the total from €603 to €582. The €21 reduction includes a €24 increase for the first buyer. Check the separate increases and decreases before approval. The buyer counts use each buyer’s combined change, so a buyer with two offsetting lines can have an unchanged total.

Use the result as a comparison at fixed demand. It cannot predict future volume, margins, promotions or checkout rounding. Neither preview changes a price, publishes a revision or satisfies the separate approval requirement.
