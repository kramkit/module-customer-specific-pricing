# KramKit Customer-Specific Pricing

**1.0.0-rc.2 · Release candidate · Magento Open Source · MIT**

Negotiate a price with one buyer or publish a shared price list to selected accounts on a website. Sales staff can explain a price, renew contracts together and trace a disputed charge to the exact agreement or list revision. ERP clients can synchronize individual contracts over REST or the CLI. Buyers can browse their negotiated prices, explore quantity breaks, download their price book and review multi-item orders from My Account. The lowest eligible price wins.

## A worked example

A product normally costs €30. Agree on €24 for one unit and a 30% discount off regular price from five units. Before tax and cart promotions, the buyer pays €48 for two units and €126 for six. A second buyer in the same group keeps the usual €30 price. A Magento special price of €19 would beat both agreements.

Now assign both buyers a shared price of €23. The first buyer pays €23 for a single unit and €21 per unit from five units. The second buyer pays €23 at either quantity. Other members of their customer group see no change. Publishing a new revision replaces its terms and assignments together.

For a configurable product, enter the exact child SKU. If only the narrow amber variant has an agreement, choosing a wide variant leaves Magento's own price in place. The selected child's agreement ID is recorded on the visible parent line.

## Install or upgrade in a disposable store

Install the exact prerelease from the Magento project root on staging. Configure Adobe Commerce Marketplace repository access if the project still needs to resolve Magento dependencies.

```sh
composer require kramkit/module-customer-specific-pricing:1.0.0-rc.2
```

On a new store, install this candidate before running Magento setup. It defers customer data access until a price explanation is requested. Upgrades from 1.0.0-rc.1 need a dependency injection rebuild and cache clean. No agreement reimport or schema change is required.

Follow the setup and validation steps below. Keep one module installation per store.

This release candidate targets Magento Open Source 2.4.9, PHP 8.4 and MySQL 8.4. See [composer.json](composer.json) for constraints. Enable Magento Catalog Inventory, Checkout, Cron, Email, GraphQL, Webapi, Ui, MSRP and ConfigurableProduct and use a supported PHP version with BCMath, intl, JSON and mbstring. Other combinations remain unverified.

Back up test data before upgrading. For a manual installation only, place the module root at `app/code/KramKit/CustomerSpecificPricing`. Run the following from the Magento root. Substitute the installed frontend theme and deploy the locales in use.

```sh
bin/magento module:enable KramKit_CustomerSpecificPricing
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy -f --area frontend --theme Magento/luma en_US
bin/magento setup:static-content:deploy -f --area adminhtml en_US
bin/magento cache:clean
```

For Hyvä, use `--theme Hyva/default`.

Upgrading from 0.10.0-alpha.1 to 1.0.0 requires no schema migration, reimport or configuration change. Replace the complete directory and recompile dependency injection. The pricing and matrix plugins use generated proxies. Always build from a clean static output directory and refresh page caches after deployment. Keep the previous code and database snapshot together for recovery.

Upgrading from 0.9.0-alpha.1 keeps the schema and configuration unchanged. Recompile and deploy from a clean static build for every active theme. Purge stale static files and full-page caches together. Verify that the served `KramKit_CustomerSpecificPricing/js/unit-price.js` matches the new build. Older scripts depend on a customer URL that the new templates omit.

When upgrading from 0.8.0-alpha.1, replace the module directory as a unit. Leaving the old `catalog_product_view.xml`, `catalog_category_view.xml` or `catalogsearch_result_index.xml` in the module would still load the previous layout. Run the schema upgrade during a suitable maintenance window. It adds two indexes on the agreement table and keeps existing rows and configuration. Allow space and time to build the indexes on large catalogs. Refresh the full-page cache, including any external page cache, after deploying all active themes.

The 0.8.0-alpha.1 update added a variant finder and an optional GraphQL argument for quick order. Existing two-column order sheets remain valid.

The upgrade from 0.6.0-alpha.1 adds the `kramkit_price_digest` table for the latest delivery attempt per website. Existing prices, list revisions and buyer settings remain in place. The daily email is off by default. Refresh Admin assets and configuration caches, and verify Magento cron and email before opting in.

The upgrade from 0.5.0-alpha.1 introduces **Enable Quick Order in My Prices**, which defaults to **No**. Refresh frontend assets before testing.

Upgrading from 0.4.0-alpha.1 introduces **Enable My Prices**, which defaults to **No** even on stores that already apply customer prices.

Upgrading from 0.3.0-alpha.1 adds list headers, per-code revision counters and customer assignments. The agreement table keeps existing IDs. New list rows use a revision ID and original SKU with a null customer ID. Update custom reports to distinguish individual agreements from shared terms. Restore a matching database and code backup to return to an earlier version.

The upgrade from 0.2.0-alpha.1 adds renewal links, ERP identifiers, expiry indexes and a table for the most recent revision of each external key. New external deliveries are disabled until sources are configured. The earlier upgrade from 0.1.0-alpha.1 adds batch and predecessor columns. Existing agreements keep their IDs. Only new CSV batches have undo metadata. Check any existing agreements on hidden child SKUs before reactivation because configurable orders now use those agreements.

A fresh install starts disabled. To pause pricing, turn off **Apply Customer Prices** in the affected scope. Recollect open carts and review in-progress orders after configuration changes. Keep the module installed while previously priced carts are active so it can clear their markers.

## Sales workflow

1. Grant separate permissions for viewing, managing and configuring agreements. View access exposes amounts and references across websites. Management includes creation, replacement, renewal, CSV import, batch undo and revocation. The REST integration has separate permissions.
2. Open **Catalog → Customer-Specific Pricing → Create agreement**. Choose a website, verify its base currency, and enter a customer ID and exact simple or virtual SKU. Preserve case and whitespace. For a variant, use its child SKU. The **Customer Prices** button on an existing customer or eligible product opens the workbench with the corresponding filter and creation field filled in.
3. Enter a fixed unit price or a percentage off regular price strictly between 0 and 100. Choose a minimum line quantity. Use positive decimals with up to four fractional digits. An optional UTC start is inclusive and an optional end is exclusive. Leave either side blank for an open window. Keep personal information out of references.
4. Use **Explain a price** for a store view, buyer, SKU and quantity. Compare the regular, Magento final and candidate unit amounts. Simulation works even while pricing is disabled and excludes cart promotions and tax display adjustments.
5. Enable **Stores → Configuration → Catalog → Customer-Specific Pricing → Apply Customer Prices** in the target scope. Review the product, cart, checkout and a test order. Repeat as another customer and as a guest.
6. To correct an active or scheduled agreement, use **Replace price**. Review the original terms and submit the new price type and value. Both the revocation and successor creation commit together. A stale review, expired original or invalid price prevents replacement. The replacement preserves the scope, threshold, window and reference.
7. Use **Revoke** to end coverage immediately. For scheduled renewals use adjacent UTC windows. Unrevoked agreements for the same website, customer, product and minimum quantity cannot overlap.
8. In **Sales → Orders**, open an order and follow its **Customer-Specific Pricing Audit** links to the recorded agreements. Revoking or replacing an agreement leaves historical order amounts intact.

## Control storefront load

**Show Customer Prices in Catalog** defaults to **Yes** under the main pricing switch. Set it to **No** for a store view to remove private price messages and their assets from product, category and search pages. The optional variant matrix also keeps its native prices. Cart pricing, My Prices and customer GraphQL requests still follow their own settings. Refresh the full-page and external page caches after changing this option.

For capacity planning, see [how to measure and limit overhead](docs/performance.md). The [concurrent buyer test](docs/concurrency.md) compares an installation without the extension, an installed but disabled pricing engine and active pricing. See the [1.0.0 results](docs/load-test.md) for one million individual agreements, up to 400 simultaneous requests and a separate measurement of the subtotal collector. See the [verification record](docs/verification.md) for functional coverage.

## Give buyers a private price book

Enable **Apply Customer Prices** and **Enable My Prices** for the target store view. A signed-in buyer can then open **My Account → My Prices**, filter by exact SKU or quantity, follow a volume break and add that quantity through Magento's normal cart. The book includes eligible standalone products. A higher-volume discount can be visible before it applies to the requested quantity. When quick order is enabled, **Find variants by parent SKU** shows eligible selections, option labels, current prices and higher winning tiers. An optional exact variant SKU narrows large results.

Buyers can download the current page or all matching items as CSV. The website base currency and catalog tax basis travel with each record. The account page formats amounts for the current display currency and tax settings. See the [My Prices guide](docs/my-prices.md) and [GraphQL contract](docs/graphql.md#my-prices-book).

## Review a quick order

Turn on **Enable Quick Order in My Prices** for a store view where My Prices is enabled. Buyers can select several variants on one page, paste a spreadsheet or upload a CSV or TSV of up to 50 SKUs. Standalone orders use two columns. For a mixed order, use `sku,qty,parent_sku` with the exact child SKU first and a blank third field on standalone rows. The review counts units already in the cart and flags the next volume break when ordering more would reduce the total. Buyers choose whether to review the suggested quantities.

Confirmation checks current prices and availability before saving the lines together. If an offer changed, the buyer can reopen the sheet for correction. See the [quick order guide](docs/quick-order.md), [standalone sheet](docs/quick-order.csv) and [mixed sheet](docs/quick-order-variants.csv).

## Work with multiple buyers

- Use **Catalog → Shared Price Lists** to assign up to 1,000 price rows to up to 500 specific customers per revision. Review additions, removals and terms that could raise prices. A different administrator must approve publication. [Shared list workflow and CSV format](docs/price-lists.md)
- On a pending revision, simulate the change for a specific store view, buyer, SKU and quantity. Check the current winner, projected winner and difference before publishing. A cheaper individual agreement or promotion can limit the effect of a list increase.
- Use [Demand impact](docs/demand-impact.md) to compare the revision against a sample CSV or recent orders from a single store view. Configured purchases count once under the selected variant SKU. Check total increases, reductions and how many buyers would pay more. Order history requires the Magento Orders permission.
- Filter individual agreements by **Status** and **Ownership**. Combine a buyer or SKU with **Scheduled** and **Manual** to review future changes. Choose **Externally managed** to trace ERP terms. The workbench keeps filters when paging or canceling an edit. **Reset filters** returns to the first page.
- From a filtered workbench, open **Matching shared price lists** to carry the customer, website and exact SKU into revision history. Filter by status to distinguish pending changes from active coverage.
- Select eligible expiring rows and choose **Renew selected**, or use **Catalog → Bulk Price Renewals** for up to 100 agreement IDs. A common adjustment changes the amount payable. Review every successor and confirm any increase with the additional permission. [Mass renewal workflow](docs/mass-renewal.md)

## Renewals and price sheets

- Open [Catalog → Price Expirations](docs/expirations.md) to triage manual agreements, external prices and shared list rows without a scheduled successor. Configure the optional [daily team email](docs/expirations.md#daily-email-for-the-sales-team) per website. The reminder command previews counts and delivery status without sending a message.
- Select an expiry window of **7, 30 or 90 days** to find active agreements ending soon. The earliest expiry comes first. Open **Schedule renewal** on a time-limited agreement. Enter the next price, optional UTC end and reference. The new agreement starts at the old exclusive end and retains its customer, product, currency, website and quantity threshold.
- Select **Review renewal** and compare both sets of terms. The estimate uses the website default store’s current regular price. It cannot predict future catalog promotions or price changes. Confirm within 15 minutes. A changed predecessor or overlapping period blocks the save. The old and new rows link to each other. Revoking a predecessor leaves separately scheduled agreements in place.
- Open **Catalog → Customer Price Imports** to validate a CSV, inspect a sample, apply the same file and review or undo a complete batch. See the [Admin import workflow](docs/admin-import.md).
- For externally owned contracts, configure website-specific grants and choose REST or the JSON Lines CLI. Repeating an accepted revision is safe. The workbench shows the source, key and revision and reserves changes for that source. See the [ERP guide](docs/erp.md).

## Operations

```sh
bin/magento kramkit:customer-pricing:explain 1 123 EXAMPLE-SIMPLE 6
bin/magento kramkit:customer-pricing:expiring --website=1 --days=30
bin/magento kramkit:customer-pricing:reminder --website=1
bin/magento kramkit:customer-pricing:expiring --website=1 --days=7 --include-renewed
bin/magento kramkit:customer-pricing:import /absolute/path/prices.csv
bin/magento kramkit:customer-pricing:import /absolute/path/prices.csv --apply
bin/magento kramkit:customer-pricing:export /absolute/path/new-export.csv --website=1 --customer=123
bin/magento kramkit:customer-pricing:undo 0123456789abcdef0123456789abcdef
bin/magento kramkit:customer-pricing:undo 0123456789abcdef0123456789abcdef --apply
```

The simulator arguments are store view ID, customer ID, exact SKU and optional quantity. The JSON field `enabled` reports actual activation. Candidate rows are active for the current scope and base currency. If a shared price wins, the result includes its revision ID in `price_list_id`.

The expiry report emits one JSON object per agreement or shared price row, ordered by UTC end and agreement ID. Choose 7, 30 or 90 days. The default is 30 days. Scheduled or current linked successors that have not ended hide their predecessors unless you specify `--include-renewed`. The report checks dates and publication status. It does not simulate cart eligibility. Output omits prices and references but includes account or list identifiers. Protect the output and check the exit code before processing it.

Import validates the full file in a transaction and rolls back by default. It can consume auto-increment IDs. Applied imports return a batch ID. Substitute that ID in both undo commands. Preview is read-only. Applying undo revokes every unchanged member together. A missing, revoked or replaced member blocks the whole operation. CLI writes use actor ID zero. See the [CSV guide](docs/import.md) and [example](docs/example.csv).

## Pricing and privacy

- Eligibility uses the quote customer, website, base currency, product ID, UTC window and line quantity. Account sharing follows Magento. Guests keep Magento pricing.
- Fixed amounts use catalog tax settings. Percentage calculations round half up to four decimal places. Candidates that round to a zero base or converted unit price are skipped. Magento handles conversion, tax, shipping and cart rules. Coupons can reduce the price further.
- Magento's final price wins ties. For equal negotiated amounts, the higher quantity threshold wins, then an individual agreement, then the older agreement ID. An existing custom quote price takes priority.
- Luma and Hyvä retain their public price and show a private per-unit message when a lower agreement wins. Product pages react to quantity and variant changes. Category and search cards request nearby one-unit offers in groups of up to 50 standalone items, one request at a time. Private responses use the logged-in session and form key and disable storage. Public indexes, structured data and sorting retain Magento prices.
- The optional KramKit Configurable Product Matrix integration merges native and customer breaks for selectable whole-unit variants. When enabled, KramKit Catalog Permissions must allow price viewing and purchase. The display also respects applicable minimum advertised price thresholds.
- Headless clients can request [standalone or selected variant prices](docs/graphql.md) using a customer token. Hidden children require their actual configurable parent.
- Quote totals reevaluate current agreements. Standard submission checks affected carts again and requests review if amounts change. A saved cart or minicart may show old totals until recollection.
- `quote_item.kramkit_price_id` and `sales_order_item.kramkit_price_id` trace the agreement. Deleting a customer removes its individual agreements and list memberships. Removing products or websites can delete associated price rows. The order retains the numeric marker and charged amounts.

## Supported scope and limitations

Use standard single-address checkout and simple, virtual or configurable products without customizable options. Bundles, paid options, multishipping, company inheritance and enforced higher contract prices are outside the 1.0.0 scope. Verify custom price-hiding rules, tax settings, currencies and checkout extensions in a disposable copy of the store before activation.

See the [verification record](docs/verification.md) and [change history](CHANGELOG.md).
