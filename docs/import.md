# Import customer pricing agreements

Individual CSV imports and exports exclude shared price list revisions. Use the [shared price list editor](price-lists.md) for those terms. To manage individual files in the browser, use the [Admin import workflow](admin-import.md). Run the CLI commands below from the Magento root using the same operating-system account as Magento.

```sh
bin/magento kramkit:customer-pricing:import /absolute/path/prices.csv
bin/magento kramkit:customer-pricing:import /absolute/path/prices.csv --apply
```

The first command validates by default. It executes the same agreement creation, database constraints, overlap checks and audit metadata writes as an applied import, inside one outer transaction on Magento's default resource connection, then rolls back all writes. No agreement rows or audit metadata persist in validation mode. Database auto-increment sequences can still advance and leave gaps. Use validation on the intended database. It requires write permission and takes database locks while checking the batch. A later applied import validates again against the current data.

`--apply` commits the complete file only when every row succeeds. Any invalid row or save failure rolls back the entire batch, including agreements and audit metadata from preceding rows. The command reports the CSV row and a safe reason without printing row contents, database errors or stack traces. A rollback failure is reported explicitly and requires checking database health before retrying. Exit status is `0` for success and `1` for failure. The first failing row ends the attempt. Imports use actor ID `0` for CLI audit metadata.

Each successfully applied CSV import receives one random batch ID containing 32 lowercase hexadecimal characters. The command prints it after the affected count. Every created agreement stores that ID and the original batch size in the same transaction as creation. Validation does not persist batch metadata or return a batch ID. Keep the printed batch ID for filtered exports and a possible batch undo.

Imports create new agreements only. They never update, revoke or replace existing agreements. Conflicting and overlapping agreements for the same website, customer, product and minimum quantity, including overlaps within the same file, are rejected. Repeating an applied file can therefore fail. For price corrections, use **Replace price** in Admin to avoid a gap in coverage. To renew an expiring row by import, start the successor at the original end time.

## File contract

Use a readable local regular file, at most 5 MiB (5,242,880 bytes), containing between 1 and 10,000 data rows. URLs and stream wrappers, including `file://`, are rejected. Use UTF-8. A UTF-8 BOM is accepted only at the start of the file. The comma is the delimiter, double quotes quote fields, and doubled double quotes escape a quote. LF, CRLF and CR line endings are accepted. Each record must occupy one physical line. Blank lines, multiline fields, control characters, missing or extra fields, and malformed quotes are rejected.

The header must contain exactly these case-sensitive columns in this order, including the optional columns.

```csv
website_id,customer_id,sku,currency_code,min_qty,price_type,price_value,starts_at,ends_at,reference
```

| Column | Contract |
| --- | --- |
| `website_id` | Existing non-admin website ID. |
| `customer_id` | Existing customer ID, compatible with the website and customer account scope. |
| `sku` | Exact existing simple or virtual product SKU, assigned to the website, without custom options. Leading and trailing SKU spaces are preserved for exact matching. |
| `currency_code` | Uppercase currency code matching the website's base currency. |
| `min_qty` | Positive plain decimal, up to eight integer and four fractional digits. A blank cell defaults to `1`. |
| `price_type` | Exactly `fixed` or `percent`. |
| `price_value` | Positive plain decimal, up to eight integer and four fractional digits. For `fixed`, the unit amount in the website base currency. For `percent`, the discount percentage off the regular price, greater than `0` and less than `100`. |
| `starts_at` | Optional UTC timestamp exactly `YYYY-MM-DD HH:MM:SS`. A blank cell is unbounded. Start is inclusive. |
| `ends_at` | Optional UTC timestamp exactly `YYYY-MM-DD HH:MM:SS`. A blank cell is unbounded. End is exclusive and must follow the start when both are supplied. |
| `reference` | Optional reference, maximum 64 characters. A blank cell is unset. |

Outer whitespace is trimmed from every field except `sku`. Decimal values must not use signs, exponent notation, thousands separators or locale decimal commas. IDs are supplied as positive decimal integers. Optional fields remain present as empty CSV cells. The header is row 1. Errors refer to the physical row number.

[example.csv](example.csv) is a structural example. Replace its website, customer, SKU, currency, values and dates with valid records for the target installation before running it.

## Export reusable CSV

```sh
bin/magento kramkit:customer-pricing:export /absolute/path/new-prices.csv --website=1
bin/magento kramkit:customer-pricing:export /absolute/path/new-prices.csv --website=1 --customer=123
bin/magento kramkit:customer-pricing:export /absolute/path/new-prices.csv --website=1 --batch=0123456789abcdef0123456789abcdef
```

`--website` is required. Optional `--customer` and `--batch` filters can be combined. Export selects nonrevoked agreements for the selected website, including future and expired agreements, and joins the current live product SKU. It writes the exact canonical headers above. It reads in pages of 500 agreements using an increasing agreement ID cursor and streams rows to disk. It does not modify agreements or their audit metadata. An empty selection creates a header-only CSV and reports an affected count of `0`.

Choose a new local file. Export rejects URLs, stream wrappers and existing files. File creation is exclusive with private permissions (`0600`). The command removes incomplete files after failure and reports any remaining cleanup. Console output contains only the count or a safe failure reason.

Export fails if a cell contains unsupported control characters, invalid UTF-8 or a spreadsheet formula prefix (`=`, `+`, `-` or `@`, including after leading whitespace or Unicode format characters). It does not alter SKUs or references to hide unsafe text. Review that source data before retrying.

The CSV contains agreement inputs only. It omits batch history, renewal links, revocation metadata and external source ownership. Keep an ERP delivery log for reconciliation. Reimporting creates new agreements and, with `--apply`, a new batch. Existing overlapping agreements still cause rejection. Split large exports into files that each satisfy the import size and row limits, retaining the canonical header in each file.

## Preview and undo an applied batch

```sh
bin/magento kramkit:customer-pricing:undo 0123456789abcdef0123456789abcdef
bin/magento kramkit:customer-pricing:undo 0123456789abcdef0123456789abcdef --apply
```

Undo defaults to a read-only preview that reports how many agreements would be revoked. It does not run writes and roll them back. `--apply` locks the batch members, rechecks eligibility and revokes the complete batch in one transaction, using actor ID `0` and a UTC revocation timestamp. It preserves the original agreements and batch metadata for audit. The command reports the affected count and never deletes rows.

Both preview and apply reject missing batches, missing members, inconsistent stored batch sizes, and any batch member that has already been revoked or replaced. Replacement requires revoking the original agreement, so it also makes the original batch ineligible. Applying a successful undo again is rejected. A failed apply rolls back all revocations and explicitly reports any unconfirmed rollback. The preview leaves the batch unlocked. Apply checks eligibility again under locks. Only batches created by an applied CSV import carry the complete metadata required for undo.
