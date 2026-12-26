# Shared price lists in Magento Admin

Open **Catalog > Shared Price Lists** to give a selected group of customers the same price terms on one website. A list code identifies the list within its website. Each submission creates a numbered revision with its own ID, customer assignment, and price rows.

## Submit a revision

1. Select **New price list**, or open the active revision and select **Prepare next revision**. The editor opens an active revision with its customers and prices filled in.
2. Choose the website, enter its base currency and give the list a name and code. A revision of an active list keeps the website, code and currency. If the website base currency changes, retire the active revision before submitting a revision in the new currency.
3. Enter 1 to 500 distinct Magento customer IDs separated by commas and paste 1 to 1,000 data rows of CSV. Each submission represents the complete desired list. Remove a customer or row from the draft to remove it from the replacement.
4. Confirm the submission and select **Submit for review**. The pending revision has no pricing effect. A list can have one pending revision at a time. Resolve it before submitting another.

### CSV fields

Use UTF-8 and a maximum size of 1 MiB. Include this exact header and one record per line. Surround a field containing a comma or quote with double quotes and double any quote inside the field.

```csv
sku,min_qty,price_type,price_value,starts_at,ends_at,reference
ITEM-001,1,fixed,12.50,,,Standard break
ITEM-001,10,percent,8,,,Volume break
```

| Field | Value |
| --- | --- |
| `sku` | The exact SKU of a simple or virtual product assigned to the selected website. Use the simple child SKU for a configurable product. Products with customizable options are excluded. |
| `min_qty` | Minimum eligible quantity. A blank value uses 1. |
| `price_type` | `fixed` for an amount in the website base currency, or `percent` for a percentage discount. |
| `price_value` | The amount or percentage, using a dot as the decimal separator. |
| `starts_at` | Inclusive start in UTC (`YYYY-MM-DD HH:MM:SS`). Leave blank to apply from publication. |
| `ends_at` | Exclusive end in UTC, using the same format. Leave blank for no scheduled end. |
| `reference` | Optional merchant reference. |

Rows for the same SKU and minimum quantity must have non-overlapping date ranges. Enter the SKU and reference as plain text without a leading spreadsheet formula prefix.

## Review, publish or retire

Filter **Revision history** by website, exact list code, customer ID, exact SKU or status. Combine filters to narrow the results. The customer filter uses the assignment recorded in each revision. The SKU filter matches the original submitted SKU, including its case and spaces. Open a revision to inspect the submitted customer IDs, original SKUs, price rows, agreement IDs and UTC timestamps. The change summary compares the revision against the active one it was prepared from. Removing a price row, shortening a price window or raising a price can increase the amount a buyer pays.

On a valid pending revision, use **Simulate price changes** with a store view on the list’s website, a customer ID, an exact SKU and a quantity. Use a customer assigned to the active or pending revision and a SKU from either revision. The read-only preview shows the winning price and source before and after hypothetical publication, plus the signed change per unit in the base currency. It uses the selected customer’s Magento final price, current individual agreements and other active lists. UTC windows and quantity breaks determine eligibility at the time shown. The preview shows amounts before tax, cart rules and display rounding. If customer-specific pricing is disabled for the selected store view, the simulation assumes it is enabled.

Use [Demand impact](demand-impact.md) to test multiple buyers and quantities together. Supply a sample CSV or, with the Orders permission, use the most recent 100 matching standalone order lines from the last 7, 30 or 90 days. Check buyers facing increases even when the overall total falls.

An administrator with the review permission and a different Admin account from the one that submitted the revision can publish or reject a pending revision. Review the assignments and prices, check the confirmation, and select **Publish revision** or **Reject revision**. Publishing also requires acknowledgment when customers were removed or existing prices could increase. If Magento flags a dependency change, use the review details to decide whether to reject the revision and submit updated terms.

Publishing switches the list to the approved revision and preserves its predecessor in history. To withdraw all prices on an active list, open the revision, confirm, and select **Retire revision**. The audit history retains the revision, submission, and review information. The module continues to evaluate remaining eligible pricing for the assigned customers.

Use the price list revision ID and agreement ID from a pricing trace to locate the revision and submitted row in history.

## Access and lifecycle

Grant **View Shared Price Lists** only to roles that can see prices and customer assignments across websites. Simulation also requires **View Customer-Specific Pricing**. Authors also need **Submit Shared Price Lists**. Reviewers need **Publish, Reject and Retire Price Lists**. The same account cannot sign off its own submission, even with both permissions. Retirement takes effect immediately after confirmation by a reviewer. If the previous revision is retired while a change is pending, reject that draft and start again.

Membership is explicit and follows Magento account sharing. Each revision stores one set of price rows and one assignment per selected account. An account can participate in several active lists. The lowest applicable unit price wins among all such lists, individual agreements and Magento's final price. Group membership alone grants no access.

A renamed SKU stops matching the originally submitted list row. Review the new SKU and submit fresh terms. Removing an account or deleting a product can remove corresponding assignments or price rows from history through database constraints. A pending revision with missing buyers or rows cannot be published. Original counts remain visible on the revision. Use independent backups for long-term retention.
