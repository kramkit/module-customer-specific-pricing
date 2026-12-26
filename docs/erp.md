# Synchronize price agreements from an ERP

Each record has a permanent identity made of website ID, source and external key. Give each contract line and quantity break its own opaque key. Keep personal data out of identifiers, URLs and references. The sending system owns revision numbers, retry scheduling and reconciliation.

## Access and scope

Under **Stores → Configuration → Catalog → Customer-Specific Pricing → External Pricing**, select the website and configure **Allowed ERP Sources**. A blank value blocks new deliveries and status requests. Existing agreements continue to participate in pricing. **Apply Customer Prices** separately controls shopper pricing.

| Example grant | Access |
|---|---|
| `atlas` | CLI and authorized Admin API users for source `atlas` |
| `atlas:12` | Magento integration ID 12 for source `atlas` |
| `atlas,atlas:12,warehouse:20` | CLI and authorized Admin API users for `atlas`, plus integration 12 for `atlas` and integration 20 for `warehouse` |

Use website-level grants to isolate accounts. A default value is inherited where Magento configuration inheritance is enabled. Check the effective configuration after changing it. The integration ID is the Magento integration entity ID, separate from its OAuth consumer ID.

Give API clients only the permissions they need. **View External Price Revisions**, **Set External Customer Prices** and **Revoke External Customer Prices** are separate ACL resources. Customer tokens and guest requests are denied. The CLI is available to users who can run Magento commands and does not use Admin role permissions.

## Contract and revision rules

- Sources have 1–32 characters, keys have 1–64. Begin with a lowercase ASCII letter or digit. The remaining characters can also include hyphens and underscores.
- A revision is an integer from 1 through 4,294,967,295. A higher number supersedes the current delivery. Gaps are allowed. Use one writer per key and serialize updates when possible.
- Each upsert sends the complete terms. The [CSV field definitions](import.md#file-contract) apply to the agreement values. Use decimal strings and UTC timestamps. An omitted minimum quantity defaults to one. Omitted optional dates and references are cleared on replacement.
- An equal revision with identical normalized terms returns `replayed`. Decimal padding and field order do not affect the comparison. Conflicting equal revisions and older revisions fail. A cancellation received before the price reserves its revision so a delayed offer cannot reactivate it. A later higher upsert can intentionally reactivate that key.
- A key cannot move to another customer or product. A higher upsert revokes the previous row and creates a linked successor in one transaction. A failed update leaves the original active. Expired replacement terms are rejected. To avoid interrupting active coverage, a future contract needs a new key and an adjacent window. A former product or customer deleted from Magento may leave a historical receipt with no live agreement. Review these cases before creating a new key.
- Externally managed agreements are read-only in the workbench. Corrections and cancellations go through the sending system. The receipt tracks the most recent accepted operation and actor. It is a delivery acknowledgment, independent of the pricing switch, availability, dates and competing promotions.

## File delivery

Prepare a UTF-8 JSON Lines file with one object per line and each key appearing once. Use at most 1,000 lines and 2 MiB per file. See [example.jsonl](example.jsonl). Replace the example IDs, website, source and SKUs before use.

```sh
bin/magento kramkit:customer-pricing:sync /absolute/path/delivery.jsonl
bin/magento kramkit:customer-pricing:sync /absolute/path/delivery.jsonl --apply
```

The default runs all checks and writes inside a transaction, then rolls back. This takes locks and may advance auto-increment counters. An applied file commits together or fails together. A successful command prints JSON with `committed`, `accepted` and `replayed` counts. Exit status 1 indicates a failure. A file replay is safe while its revisions are still current. If a more recent delivery has arrived, reconcile the affected keys before sending another file.

Example cancellation in a subsequent file

```json
{"website_id":1,"external_source":"atlas","external_id":"contract-71-line-1","operation":"revoke","revision":2}
```

## REST delivery

Use Magento's authenticated REST transport over HTTPS with JSON requests. The following routes are relative to `/rest/<store_code>`. The explicit website ID determines pricing scope. Each request operates on a single contract key.

| Method | Route | Permission |
|---|---|---|
| PUT | `/V1/kramkit/customer-prices/1/atlas/contract-71-line-1` | Set External Customer Prices |
| GET | `/V1/kramkit/customer-prices/1/atlas/contract-71-line-1` | View External Price Revisions |
| POST | `/V1/kramkit/customer-prices/1/atlas/contract-71-line-1/revoke` | Revoke External Customer Prices |

PUT request body

```json
{"revision":"1","customerId":"123","sku":"EXAMPLE-SIMPLE","currencyCode":"EUR","priceType":"fixed","priceValue":"24.00","minQty":"1","reference":"Contract-71"}
```

Optional date fields are `startsAt` and `endsAt`. A POST to the revoke route needs only the next revision.

```json
{"revision":"2"}
```

Example receipt

```json
{"revision":1,"operation":"upsert","agreement_id":204,"result":"applied","updated_at":"2026-12-26 12:00:00"}
```

A status read returns `current`. The agreement ID can be absent for a cancellation that arrived before creation. A missing key has no receipt. After a timeout, read the latest receipt and retry the unchanged revision if needed. Correct validation errors at the source. Check the workbench for the offer amount, quantity threshold and predecessor.
