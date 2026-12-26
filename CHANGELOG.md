# Change history

## 1.0.0-rc.2 · 2026-12-26

- A new Magento installation can discover the price explanation command before customer tables exist. The simulator now loads only when the command runs.
- The Admin expiration report handles an invalid website filter without a PHP 8.5 deprecation. Invalid filters still return a validation message.
- Added a regression test for command discovery and corrected a PHP 8.5 warning in a quick order test.
- Upgrade from 1.0.0-rc.1 by rebuilding dependency injection and cleaning the cache. The schema, agreements and public interfaces are unchanged.

Use this candidate for staging and merchant acceptance.

## 1.0.0-rc.1

Public release candidate for staging and merchant acceptance. The runtime files match the locally tested 1.0.0 build.

- Catalog, cart and price-book queries stream individual and shared agreement rows in one database read. Only products with competing agreements require sorting. The highest eligible threshold wins a tie, followed by individual terms and the lowest agreement ID. The native price still wins ties against customer prices.
- Guest and disabled carts defer the agreement lookup service. Matrix pricing defers session, catalog and tax services until needed. Each product still receives a fresh visibility decision for the current buyer.
- My Prices and variant pages fetch one candidate beyond the requested page size first. Sparse results continue in bounded batches with the same 500-candidate scan limit. Full price-book exports keep their independent limits.
- GraphQL resolves both variant SKUs in one lookup before loading product models. The exact catalog spelling, parent relationship and current buyer permissions are still required.
- Added [load tests with up to 400 clients](docs/concurrency.md) including a separate Magento installation without the module. Added disposable-store tests for individual Admin permissions, order placement, invoicing and offline refunds.
- The schema, configuration, stored agreements and public API payloads are unchanged from 0.10.0-alpha.1. Recompile generated code, redeploy static files and clean caches.

## 0.10.0-alpha.1 · Local pilot

- Product and listing pages use the theme's customer section to decide when to request an offer. The price endpoint checks the current session and form key. This saves one extra customer-section request on eligible page views.
- Catalog and cart lookups skip quantity breaks above the requested quantity or batch maximum. Checkout can check for current coverage without loading and sorting every agreement. Price books, future breaks and explanations retain the full set.
- Reduced the work needed to find linked renewals on large agreement tables. The expiry report and bulk renewal checks use the existing renewal index on the reference dataset.
- Added a [concurrent buyer test](docs/concurrency.md) for guest pages, private offers and cart totals. It validates each response against the expected buyer prices and reports errors and latency.
- No schema changes from 0.9.0-alpha.1. Recompile, rebuild static files from a clean output directory for all active themes and refresh page caches.

## 0.9.0-alpha.1 · Local pilot

- Added **Show Customer Prices in Catalog** per store view. Turning it off removes the price script, stylesheet and markers from product, category and search pages. It also stops private catalog responses and matrix adjustments. Cart prices, My Prices and GraphQL remain independent.
- Category and search pages load nearby offers in one batch at a time, with up to 50 product IDs. Switching accounts or hiding the page clears private messages and pending work.
- The agreement workbench filters by UTC status, upcoming expiry and manual or external ownership. Paging and opening or canceling an edit retain the filters. Added indexes for upcoming starts and external sources.
- Demand impact groups active terms by buyer and loads the catalog in one store emulation. Each quantity still goes through native pricing. The full candidate breakdown remains available in **Explain a price**.
- Replace the previous module directory, run the schema upgrade and recompile. Redeploy storefront and Admin assets, then refresh layout and full-page caches. See [performance checks](docs/performance.md).

## 0.8.0-alpha.1 · Local pilot

- Added a private variant finder to My Prices. Buyers can select several negotiated variations of a configurable product, compare breaks and review their quantities together. Search by exact parent SKU and optionally by exact child SKU.
- Extended quick order to mixed standalone and variant purchases. The optional third column identifies the parent. Suggested quantities, failed confirmation recovery and cart verification preserve the selection. Existing two-column sheets remain valid.
- Added `parent_sku` and store-specific variant option labels to the authenticated GraphQL price book. Variant discovery follows the quick order setting.
- Extended the recent-order demand estimate to include configurable selections, count the parent quantity once and handle cancellations recorded on both items.
- No schema changes. Recompile dependency injection, refresh frontend assets and clean caches after upgrading.

## 0.7.0-alpha.1 · Local pilot

- Added a demand preview to pending shared price lists. Compare current and proposed prices against up to 100 sample rows or the last 100 matching standalone order lines. Check gross increases and reductions, net changes by buyer and winning price sources. Using order history requires permission to view orders.
- Added **Catalog → Price Expirations** with website, UTC window and price type filters. The queue and CLI use the same eligibility rules and exclude covered renewals by default.
- Added a daily website digest with aggregate counts and dates. It is off by default. Preview its status with `kramkit:customer-pricing:reminder --website=1`.
- Added explicit Magento Cron and Email dependencies and a table holding the latest digest attempt per website. Run `setup:upgrade`, compile dependency injection and redeploy Admin assets.

## 0.6.0-alpha.1 · Local pilot

- Added optional quick order to My Prices. Buyers can select several quantities on one page or paste or upload a CSV or TSV with up to 50 SKUs.
- Added a review that includes quantities already in the cart, checks availability and offers a second review when the next volume break reduces the total.
- Added single-use confirmations, a fresh price and cart check, transactional Magento cart updates and one-time recovery of a rejected sheet.
- Added an explicit Magento Catalog Inventory dependency. Quick order stays off until enabled for the store view. Existing price terms and book settings are preserved.

## 0.5.0-alpha.1 · Local pilot

- Added the opt-in My Prices area for signed-in buyers, with exact SKU search, quantity thresholds, localized display, private CSV downloads and Magento cart submission.
- Added the customer-only `customerPriceBook` GraphQL query with bounded pagination, active shared and individual offers, higher winning tiers and the current offer's end time.
- Added before-and-after simulation for a pending list revision, including removed accounts and products, competing agreements, native pricing and stale-review protection.
- Added automated checks for browser history restoration, access boundaries, export safety and agreement changes from preview to publication.

## 0.4.0-alpha.1 · Local pilot

- Added shared price lists with explicit website and account scope, quantity breaks, revision history, reviewer separation, and change comparisons with price-increase warnings.
- Combined active shared and individual prices in one lookup for each target batch. Added shared revision links to the simulator and historical order audit. Shared rows stay out of individual CSV exports and manual changes.
- Added agreement selection and reviewed bulk renewals with signed adjustments, an additional permission for increases, and all-or-nothing successor creation.
- Added the website-scoped expiry report, shared list and renewal integration scripts, and shared-list support in the subtotal benchmark.

## 0.3.0-alpha.1 · Local pilot

- Added an expiry worklist and two-step scheduled renewal with a unit-price comparison, adjacency checks and bidirectional agreement links.
- Added customer and product editor shortcuts, Admin CSV validation, reviewed import, batch history and confirmed undo with actor attribution.
- Added a website-scoped ERP service with separate REST operations, source grants, delivery receipts and an atomic JSON Lines command. Stale, conflicting and interrupted updates fail without committing partial changes.
- Added a customer-only GraphQL query for a selected configurable variant. The query and storefront now share the same variant eligibility checks.
- Added a repeatable delivery integration script, revision and permission tests, and evidence for the 10,000-row CSV limit.

## 0.2.0-alpha.1 · Local pilot

- Added configurable child pricing, visible order-line tracing and optional private matrix breaks.
- Added account-aware Hyvä and Luma product and listing messages, visibility checks and a customer-only GraphQL batch query.
- Added reviewed, atomic price replacement with predecessor links, precise SKU handling and a permission-controlled order audit.
- Added import batch IDs, filtered private CSV export and all-or-nothing undo with a read-only preview.
- Added variant integration coverage, browser-side regression tests, a repeatable subtotal benchmark and upgrade evidence.

## 0.1.0-alpha.1 · Local pilot

- Added website-bound agreements for individual buyers and standalone products with quantity breaks, currency checks and UTC schedules.
- Added Admin search, creation, revocation and simulation with separate role permissions.
- Added CLI price explanation and bounded CSV validation or transactional import.
- Added a private Luma product-page price, scoped cart pricing, a submission check and agreement IDs on quote and order lines.
- Added unit and disposable-store integration checks. Compatibility testing and merchant acceptance are still in progress.
