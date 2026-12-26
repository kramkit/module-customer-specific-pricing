# Local verification

The 1.0.0 checks and earlier reference runs used Magento Open Source 2.4.9, PHP 8.4.18 and MySQL 8.4.8. The module was installed under `app/code` in an isolated store. Results apply to the tested configurations.

## 1.0.0-rc.2 verification

On Magento Open Source 2.4.9, the previous candidate loaded customer metadata during command discovery before setup had created the EAV tables. A clean installation with the deferred simulator completed all setup steps. After compilation, the explanation command selected the expected €24 agreement for a €30 product.

With the optional Catalog Permissions interface available, 1,111 PHPUnit tests passed with 9,162 assertions on both PHP 8.4 and 8.5. These local checks do not establish compatibility with a merchant's theme, tax settings, payment services or extensions.

## Reproduce the automated checks

Start from the Magento root. Keep outbound email, third-party integrations and real payments disabled. Use dedicated test accounts, a disposable database and products that can be viewed and bought by the selected customer.

```sh
vendor/bin/phpunit --do-not-cache-result --fail-on-phpunit-notice --fail-on-phpunit-deprecation --bootstrap app/bootstrap.php app/code/KramKit/CustomerSpecificPricing/Test/Unit
node --test app/code/KramKit/CustomerSpecificPricing/Test/Frontend/*.test.cjs
```

For the standalone and variant integration scripts, enable pricing, select a registered customer with no previous agreements for the target SKUs, and use the website's base currency. Use no tax, no promotions, a regular unit price of at least 10, standard quantity increments and at least six saleable units. Replace the database, store view ID, customer ID and product identifiers below.

```sh
export PRICING_TEST_DB=disposable_shop
php app/code/KramKit/CustomerSpecificPricing/Test/Integration/pricing.php "$PWD" 1 123 EXAMPLE-SIMPLE
php app/code/KramKit/CustomerSpecificPricing/Test/Integration/variants.php "$PWD" 1 123 PARENT-SKU HIDDEN-CHILD-SKU OTHER-PARENT-SKU
```

The variant test uses the exact configurable child and reads its attributes from Magento. Supply a different unrelated parent as the last argument to exercise relationship checks. The scripts check the database name, create temporary agreements, exercise Magento and roll back. They dispatch customer session events and can advance database sequences. They do not submit orders. The order and HTTP checks below were separate acceptance runs.

## Local acceptance for 1.0.0

The tested stack was Magento Open Source 2.4.9, PHP 8.4.18, MySQL 8.4.8 and en_US. The HTTP tests used production mode with generated dependency injection and deployed assets. The initial build installed the 0.10.0-alpha.1 archive, then upgraded the module with 1,000,000 individual agreements and one shared agreement. All rows survived the upgrade. A second clean install of 1.0.0 passed the Magento schema check and 14 standalone pricing checks. The reference application without pricing was restored and checked separately.

| Area | Result |
|---|---|
| PHP | 1,110 PHPUnit tests passed with 9,153 assertions. |
| Build checks | 15 JavaScript tests, 240 PHP and template syntax checks, 33 Magento XML schema validations and strict Composer validation passed. |
| Magento | 256 assertions across 14 scenarios passed. These covered standalone and variant prices, quick order, variant orders, price books, lists, renewals, ERP delivery, reminders, layout, checkout lookups, forecast parity, the offline order lifecycle and Admin access. |
| Admin | Four temporary roles exercised the 11 pricing permissions. Viewing an agreement did not grant editing, publishing a list did not grant draft submission, and scheduling bulk renewals did not grant approval of increases. The test verified rollback of the roles and rules. |
| Order | Magento placed a two-unit order with the negotiated unit price and agreement ID, recorded the offline payment, issued a paid invoice and refunded the full amount including shipping with an offline credit memo. The quote, order, invoice and credit memo rolled back. |
| GraphQL | Six HTTP checks covered two distinct buyer amounts, a wrong parent, wrong casing on each SKU and a missing SKU. Each response required a no-store header. |
| Storefront | The Hyvä and Luma static scripts matched the module source. Both storefront themes and Magento Admin compiled for en_US. |
| Hyvä browser | An initial navigation timed out during the load test. After the run, the product page showed the public €30 price and a private €8 unit price excluding tax for the signed-in buyer. Signing out removed the private price. |
| Tax display | In the clean store, a €8 agreement with a 20% test rate displayed €8.00 excluding tax, €9.60 including tax or both amounts according to the three Magento catalog display settings. The test rolled back the temporary tax rule and agreement after each case. |
| Performance | [Review the full comparison](load-test.md) before planning capacity. Enabled pricing, disabled pricing and a Magento installation without the module were measured separately. |

### Reproduce the two new Magento scenarios

Use an isolated database with all integrations and outgoing email disabled. The Admin check creates temporary roles without assigning users. It rebuilds the ACL cache. The order test needs a fresh .test account with no cart, a simple SKU with stock for two units, a lower agreement for two units and matching base and display currencies. Enable Check / Money Order and flat-rate shipping. Disable order emails, tax and promotions. Replace the example IDs, price and SKU before running.

```sh
export PRICING_TEST_DB=disposable_shop
tests=app/code/KramKit/CustomerSpecificPricing/Test/Integration
php "$tests/admin-access.php" "$PWD"
php "$tests/order-lifecycle.php" "$PWD" 1 123 SAMPLE-ITEM 8.00 456 flatrate_flatrate
```

The offline flow uses Magento’s order refund service. An exploratory attempt to use the invoice refund service on this fixture reached a quantity type error in Magento's invoice validation path. Online payment captures, gateway refunds, partial refunds and email delivery remain outside these results. Transaction rollback does not restore sequence numbers or undo external observer actions. Keep the database disposable.

## Earlier reference run for 0.10.0-alpha.1

Upgraded the isolated store from the 0.9.0-alpha.1 archive. Magento setup, dependency compilation, schema status and en_US deployments for Admin, Luma and Hyvä passed. Reusing the earlier static output initially served the previous script. Rebuilding the affected theme assets from clean output produced byte-identical copies of the new price script for both storefront themes.

| Check | Observed result |
|---|---|
| Automated | 1,100 PHPUnit tests with 8,869 assertions, 15 JavaScript tests, 237 PHP and template syntax checks, 33 Magento XML schema validations and strict Composer validation passed. |
| Magento | 199 checks passed across 12 scenarios covering pricing, variants, quick order, variant ordering, price books, lists, renewals, delivery, reminders, layout, forecast parity and checkout lookups. |
| Checkout | Each valid coverage probe issued one query. Guest and empty probes issued none. Revoked terms disappeared on the next read. The integration test rolled back the fixture changes. |
| Hyvä browser | A guest saw €30. A signed-in buyer saw a private €8 unit price alongside €30 at quantities one and two. After sign-out only the public price remained. The cart stayed empty. |
| Volume pricing | At quantity one the bounded lookup returned about 80% fewer rows for both ten and 100 products. All 22,000 winner comparisons matched the unrestricted lookup. |
| Concurrent requests | Four runs of 200 clients making eight consecutive requests each produced 6,400 validated responses. Both settings showed seconds of waiting under saturation. See the [load test](concurrency.md) for the initial connection failures, changes to the local queues, latency and test procedure. |

To reproduce the checkout probe, prepare three different customers for the same exact SKU. Give the first only individual terms, the second only a published list and the third no coverage. Use a disposable database. The script temporarily revokes the fixture rows inside a transaction and checks that rollback restores coverage.

```sh
PRICING_TEST_DB=disposable_shop php app/code/KramKit/CustomerSpecificPricing/Test/Integration/checkout-lookup.php "$PWD" 1 123 124 125 EXAMPLE-SIMPLE
```

## Earlier reference run for 0.9.0-alpha.1

The upgrade from the previous archive retained 1,000,000 individual agreements and 200 shared list rows. Both new indexes were present after setup. Magento reported an up-to-date schema. Dependency compilation and en_US static deployment passed for Magento Admin, Hyvä default and Magento Luma.

| Check | Observed result |
|---|---|
| Automated | 1,083 PHPUnit tests with 8,709 assertions, 9 JavaScript tests, 232 PHP and template syntax checks, 33 XML schemas and strict Composer validation passed. |
| Magento | 173 checks across 10 integration scenarios passed. These included the existing order, quote, list, account, expiry and delivery flows, a listing response check and 21 mixed-buyer forecast checks. |
| Layout | 24 checks covered product, category, search and home page layouts across two stores. Both the main switch and catalog-only switch were exercised. A real Hyvä product response omitted the script, stylesheet and marker when either was off and included each once when on. |
| Store separation | On the second store with catalog display off, all 14 standalone checks passed, including cart pricing and empty product and listing responses. A customer from a different website was rejected. |
| Private HTTP | The guest received no messages. After login the buyer received €8 for one and three units. The listing returned the two discounted SKUs and omitted the unpriced one. After logout both endpoints again returned no private prices. |
| Hyvä browser | An initial check did not show the private message. On a foreground retry the signed-in page showed €8 beside the €30 public price. With the final assets the buyer saw €8 at both one and two units. After logout the page showed only €30. The check stopped before adding to the cart. |
| Admin browser | Scheduled and Manual found the expected future agreement. Active window and Externally managed identified the source and read-only status. Canceling a renewal preserved the customer, status and ownership. Reset returned to 25 unfiltered rows. |

### Reference timings

The isolated Magento instance used an Apple M2, a local MySQL socket and a 256 MiB InnoDB buffer pool. The compiled subtotal run used 500 synthetic buyers with two fixed breaks for each of 1,000 products, plus a separate shared list with 100 products and two assigned buyers. The test buyer had no individual agreements. The pending revision included the same 100 products. After five warm-ups, the script timed 100 collections per case and counted queries in a separate pass.

| 100-line subtotal | p50 ms | p95 ms | p99 ms | Agreement queries | Base subtotal |
|---|---:|---:|---:|---:|---:|
| Pricing off, buyer | 2.706 | 3.017 | 3.399 | 0 | 5,405 |
| Pricing on, buyer | 6.513 | 6.783 | 6.884 | 1 | 100 |
| Pricing off, guest | 2.723 | 2.946 | 3.589 | 0 | 5,405 |
| Pricing on, guest | 2.685 | 2.863 | 2.880 | 0 | 5,405 |

The buyer p95 difference was 3.766 ms. Small differences between guest runs are within the observed timing variation. These single-process measurements exclude quote construction, HTTP, checkout, concurrency and cold starts.

Before adding the million other terms, the same developer-mode installation ran the following comparison with identical active and pending lists. Each result is the median of five previews after one warm-up, with a separate SQL profiler pass. The previous version failed the new single-lookup assertion as expected. All before and after amounts and winning sources matched.

| Demand from one buyer | 0.8 median ms | 0.9 median ms | SQL statements before / after | Active lookups before / after |
|---|---:|---:|---:|---:|
| 100 products | 498.312 | 26.568 | 1,726 / 32 | 100 / 1 |
| 100 quantities of one product | 514.280 | 15.537 | 1,726 / 32 | 100 / 1 |

With the million additional rows and compiled dependency injection, the same previews took 22.175 ms and 12.654 ms respectively, each with 32 statements and one active lookup. In a separate workbench diagnostic on that data distribution, the first page of empty Scheduled and Externally managed results took 555.67 and 545.26 ms before indexing. After the schema upgrade and statistics refresh, EXPLAIN selected the start and source indexes and the two reads took 0.14 and 0.11 ms. These are individual samples for sparse filters. Common values, deep pages and write-heavy workloads need their own measurements.

### Reproduce the new checks

Use a disposable store with two buyers in separate customer groups. Publish a shared list of 100 saleable simple products priced at one base unit each from quantity one. Prepare a pending replacement at two base units each, keeping both buyers. Use regular prices above two with no competing discounts, and no existing tiers for the first SKU. The parity script inserts a temporary group tier and an individual agreement, compares each row with the single-product simulator and rolls back. Table sequences can advance. Replace the example IDs with the store view, assigned buyer IDs and the active and pending revision IDs in your fixture.

```sh
export PRICING_TEST_DB=disposable_shop
tests=app/code/KramKit/CustomerSpecificPricing/Test/Integration
php "$tests/subtotal.php" "$PWD" 3 123 7
php "$tests/forecast-performance.php" "$PWD" 3 123 8
php "$tests/forecast-parity.php" "$PWD" 3 123 124 8
php "$tests/catalog-layout.php" "$PWD" 3 on
```

Repeat the subtotal test with the main switch off. For the display test, restore the main switch, set **Show Customer Prices in Catalog** to No, clean the caches and rerun the layout test with `off`. Repeat the standalone pricing test with a buyer from the correct website. Restore the original configuration. See [performance and deployment checks](performance.md).

The run did not establish production throughput, checkout latency under load or compatibility with custom pricing extensions. The layout checks cover merged category and search XML. Live search, external page caches and real shopper traffic require separate acceptance.

## Earlier reference run for 0.8.0-alpha.1

Enable customer prices, My Prices and quick order for a test store. Use a fresh registered buyer with no existing cart or terms. Select a configurable parent, two saleable hidden variants of that parent, one visible standalone simple SKU and an unrelated configurable parent. Use plain SKUs, stock of at least five units, no custom options, no promotions, no tax, website base currency and regular prices of at least 20. Replace the sample identifiers.

```sh
export PRICING_TEST_DB=disposable_shop
php app/code/KramKit/CustomerSpecificPricing/Test/Integration/variant-order.php "$PWD" 1 123 PARENT CHILD-A CHILD-B STANDALONE OTHER-PARENT
```

The script signs the buyer in, creates four temporary terms, saves a mixed cart twice and verifies failure recovery after a price revocation. It rolls back the database transaction and checks that no test cart or agreement remains. Use a dedicated disposable database. The price book integration script also checks recent configurable orders by inserting temporary linked order records.

| Check | Observed result |
|---|---|
| Upgrade | Installed 0.7.0-alpha.1, created eight individual and four shared price rows across two websites and upgraded. All 12 rows remained, with two active and two pending revisions. Magento reported the schema up to date. |
| Build | Dependency injection compilation, strict Composer validation, 32 Magento XML schema checks and PHP syntax checks across 226 PHP and template files passed. The en_US My Prices CSS and history script matched the deployed Hyvä and Luma assets. |
| Automation | 1,051 PHP tests with 8,503 assertions and five JavaScript tests passed. Nine Magento scripts passed 151 checks covering standalone pricing (13), configurable pricing (25), quick order (10), variant orders (18), price book and demand (21), shared lists (22), renewals and expirations (16), ERP delivery (13) and reminders (13). |
| Mixed cart | The first confirmation stored two distinct selections under the same parent plus a standalone item for €71. Adding more to the existing lines produced a €130 review. The suggested quantity brought that to €120. The saved rows were €50, €36 and €34, with separate winning agreement IDs. A revoked price blocked a later confirmation without changing stored lines. Retry preserved the parent SKUs. |
| Browser, Hyvä | The buyer selected four units of one variant and two of another. The original €84 review offered a €74 alternative. The buyer reviewed and confirmed five and two units. Magento showed two separate visible lines at €50 and €24. The stored quote matched the browser. |
| Browser, Luma | The optional exact variant filter showed only the requested selection at €12 per unit. Two units produced a €24 review and cart subtotal. The cart separately displayed a €10 shipping estimate. |
| HTTP | Both themes redirected signed-out variant searches to login with private, no-store headers. A signed-in multipart CSV upload produced a €71 review without saving a cart. The same file with an unrelated parent offered no confirmation. |
| GraphQL | An authenticated customer loaded a single variant per page, a tier-only sibling, two localized option labels and a shared price of €12 at quantity two. Wrong-case SKUs, a wrong parent and a hidden direct SKU returned no offers. An unavailable sibling stayed hidden. Guests and requests switching to a different website received no private prices. The temporary customer token was revoked. |
| Order history | The selected child was repriced using the parent quantity. Cancellations mirrored on both records counted once. Different parent and child cancellation quantities, standalone items, nested items, mismatched orders and stores, and the latest 100 qualifying lines were checked. |

The browser checks stopped at the cart. Payment, fulfillment, refunds, high-latency inventory services and third-party cart observers remain outside this run. See [My Prices](my-prices.md), [Quick order](quick-order.md) and the [GraphQL contract](graphql.md).

## Earlier reference run for 0.7.0-alpha.1

Run these checks on an isolated database without background workers. Use the store and product prerequisites in the earlier price book and renewal runs below. Select buyers with no previous purchases of the test products. The price book script now inserts temporary order records inside a transaction and rolls them back. Use test data only. Order triggers can run, database sequences can advance and the price list audit history remains.

For reminders, choose a website with an active default store, at least one qualifying price expiring in the next 30 days and an empty reminder ledger. The script uses an in-memory mailer, temporarily records real delivery attempts in the test database and checks removal of its own reservation. Keep outbound email disabled. Replace all IDs and SKUs with suitable fixtures.

```sh
export PRICING_TEST_DB=disposable_shop
php app/code/KramKit/CustomerSpecificPricing/Test/Integration/price-book.php "$PWD" 1 123 124 EXAMPLE-A EXAMPLE-B 7 8
php app/code/KramKit/CustomerSpecificPricing/Test/Integration/renewals.php "$PWD" 1 125 EXAMPLE-OTHER 7
php app/code/KramKit/CustomerSpecificPricing/Test/Integration/reminders.php "$PWD" 1
bin/magento kramkit:customer-pricing:reminder --website=1
```

| Check | Observed result |
|---|---|
| Upgrade | Installed 0.6.0-alpha.1 and created four individual agreements, three active shared rows and three pending rows. All ten remained after the schema upgrade. The active and pending revisions retained their status. Reminders started disabled. Magento reported all modules up to date. |
| Build | Dependency injection compilation, Admin en_US deployment, strict Composer validation, 31 Magento XML schema checks and syntax checks on 216 PHP and template files passed. All three deployed Admin stylesheets matched the source. |
| Automated checks | 948 PHP tests with 7,016 assertions and five JavaScript tests passed. Eight Magento scripts passed 132 checks across quick order (10), standalone pricing (13), configurable variants (25), price book and demand (20), shared lists (22), renewals and expirations (16), ERP delivery (13) and reminders (13). |
| Admin demand preview | Sample demand and 30-day order history each showed €603 before publication and €582 after across two buyers, five purchases and 27 units. An individual price of €21 limited the proposed €23 price. The pending revision remained unpublished. |
| Limited Admin roles | A viewer with list access and no Orders permission could preview the sample and saw no order history form. The result separated +€24 in increases from −€45 in reductions, with one buyer paying more and one paying less. A second role with individual view access saw only the two manual expirations and no shared filter, shared count or renewal action. |
| Demand boundaries | Two purchases of six never received the ten-unit break. A fractional quantity, a departing buyer and partially canceled lines were repriced. Guest, wrong-store, canceled and out-of-window purchases were excluded. A 101st eligible line triggered the limit notice and only the latest 100 counted. |
| Expiration queue | Magento Admin showed two manual prices and one shared row in 30 days. The seven-day window showed two rows and the shared filter returned one. Database checks verified the UTC boundaries, linked renewals, external ownership, stable paging across equal end dates and agreement IDs identical to the CLI report. |
| Configuration | An enabled digest with a blank address, inherited blank address or several addresses was rejected before an existing website override could be removed. A single valid address was normalized and saved. The disabled default did not change on a second website. |
| Mail handling | The native Magento template rendered into an in-memory transport with the expected dates and counts. The CLI omitted the recipient. With Magento email disabled, the cron entry point made no reservation. A simulated transport failure blocked a second attempt, and a new UTC day permitted a fresh submission. No messages left the test environment. |
| Concurrency | Five PHP processes competed for a new website reservation. One won. The next simulated UTC day, five processes competed for the existing row and one won again. |

Real mailbox delivery, third-party SMTP plugins, scheduled execution under an external cron daemon and large remote order databases remain unverified. Demand history currently covers standalone simple and virtual items. See [Demand impact](demand-impact.md) and [Price Expirations](expirations.md).

## Earlier reference run for 0.6.0-alpha.1

Enable **Apply Customer Prices**, **Enable My Prices** and **Enable Quick Order in My Prices** in the selected test store. Use a new buyer without an active cart or price terms and two visible simple SKUs without options. Use regular prices above 15, at least five saleable units per product, the website base currency, no tax and no promotions. Pass the root, store view ID, customer ID and two distinct SKUs.

```sh
PRICING_TEST_DB=disposable_shop php app/code/KramKit/CustomerSpecificPricing/Test/Integration/quick-order.php "$PWD" 1 123 EXAMPLE-A EXAMPLE-B
```

The script creates three price agreements, signs the buyer in, reviews and saves two batches, tests rejection after revoking a winning price, then rolls back. It checks that no agreements or active carts remain. Use a disposable database because customer events and quote observers can have other effects.

| Check | Observed result |
|---|---|
| Upgrade | Installed 0.5.0-alpha.1 and created 15 individual terms and two shared rows. All 17 remained after upgrading. Quick order was off by default. Magento reported the database up to date. Dependency injection compilation, 27 Magento XML schemas, strict Composer validation and PHP syntax checks for 181 files passed. The deployed en_US CSS and history guard matched the source on Luma and Hyvä. |
| Automated tests | 789 PHP tests passed with 5,775 assertions, plus five JavaScript tests. The seven Magento scripts passed 103 checks in total. Quick order passed 10, standalone pricing 13, configurable variants 25, the price book 12, shared lists 22, renewals 8 and ERP delivery 13. |
| Buyer selection | In a desktop Hyvä browser the buyer selected ten units at €15 and five at €30. The review and the saved Magento cart both showed €300. Pasting two more lines for one unit each showed 11 and six units, totaling €345, without confirming a second addition. A redundant header was removed from row submissions and line numbering was rechecked. |
| Files and scope | Real multipart requests accepted UTF-8 CSV with a byte order mark and TSV. A separate Luma website saved ten units at €20 plus three at €34 for €302. Duplicate, ambiguous, oversized, malformed and wrong-format submissions were rejected. The full price book export cannot accidentally act as an order sheet. |
| Protection | Guest requests, wrong methods and bad form keys produced private errors. Wrong-case, hidden, unassigned and native-winning items exposed no negotiated amounts. Another buyer could not reuse a token. Replay, superseded reviews, changes in another session, a revoked price and loss of stock blocked confirmation. Disabling only quick order on one store view kept My Prices and CSV available while closing both new endpoints. |
| Rounding and savings | Three units at €12.3457 produced a €37.05 base line after Magento unit rounding. Nine units of another SKU at €19 made the reviewed total €208.05. The higher threshold of ten at €15 reduced that estimate to €187.05. The optional second review made no cart writes. Confirming the original quantities kept nine and three for a cart subtotal of €208.05. Another buyer accepted the suggested quantities and the saved cart held ten and three, with €150 and €37.05 lines and a €187.05 subtotal. |
| Transaction failure | A temporary database trigger in the isolated test refused the second item update. The first change rolled back, no internal error text appeared in the buyer page, and the original input was available for one further review. With the failure removed, the same input succeeded. |
| Capacity | An isolated third website made 50 synthetic simple SKUs visible and eligible. Each of the 50 order lines received its own agreement marker. Two units each at €5.6725 produced a €567 estimate and saved base subtotal. The test rolled back and the temporary buyer was absent. |

The local 50-SKU service check took 99 ms to review and 308 ms to confirm in one warm process, excluding startup, network and checkout. These are individual observations. They do not predict production latency or concurrent behavior. Verify the [quick order workflow](quick-order.md) with the target store's tax basis, currencies, stock providers and checkout integrations before enabling it.

## Earlier reference run for 0.5.0-alpha.1

Enable **Apply Customer Prices** and **Enable My Prices** for the test store. Use two dedicated buyers without active terms, two visible, saleable, simple SKUs worth at least 20 each at quantity ten, and two different Admin accounts. The first buyer needs an empty price book. The following script accepts the Magento root, store view ID, buyer IDs, SKUs, author ID and reviewer ID. It commits real list revisions and an individual price in the disposable database, then retires the test list and revokes the price. History remains.

```sh
PRICING_TEST_DB=disposable_shop php app/code/KramKit/CustomerSpecificPricing/Test/Integration/price-book.php "$PWD" 1 123 124 EXAMPLE-A EXAMPLE-B 7 8
```

| Check | Observed result |
|---|---|
| Upgrade | Upgraded from 0.4.0-alpha.1 with ten individual prices, three published rows and two pending rows. All 15 remained. My Prices was disabled by default. Schema checks, dependency injection compilation, en_US asset deployment for Admin, Luma and Hyvä, strict Composer validation and 25 Magento XML schema checks passed. |
| Automation | 626 PHP tests passed with 3,639 assertions. Five JavaScript tests passed. The price book, shared lists, renewals, standalone pricing, variants and ERP integration scripts passed 12, 22, 8, 13, 25 and 13 checks respectively. |
| Hyvä | The account page displayed €19 for one unit and €15 from ten. A separate SKU offered €42 from three and €36 from six. Selecting the ten-unit link applied both SKU and quantity. The Magento cart showed ten units at €15 and a €150 line total. The line was removed. |
| Luma | On another website the corresponding account showed €24 at one and €21 at five. The quantity link retained the exact SKU. |
| Privacy | A layout rebuild initially produced an empty Hyvä account block. Resolving the page configuration before obtaining the block fixed the issue. Both themes were rechecked. Browser Back after logout from a populated book returned to sign-in without prices. A separate unassigned account saw no offers. |
| Transport checks | 38 local HTTP assertions covered account content, correct title and prices, exact SKU handling, native and hidden item exclusions, real customer GraphQL tokens, cursor paging and CSV access. Invalid form keys, wrong methods and bad quantities returned private errors. Disabling the feature hid navigation, denied account, CSV and book query access, and kept existing standalone pricing available. |
| Revision review | An Admin preview for six units showed €19 before and €21 after, a €2 increase. A remaining individual price beat the €23 draft. The draft stayed pending. Separate integration checks published a test revision and verified that the resulting buyer amount matched its preview. |
| Order history | With email disabled and an offline payment method, the book and order showed four units at €11.50 each. After changing the agreement to €9, an invoice for two retained a €23 merchandise subtotal and a one-unit credit memo retained €11.50. Reordering four used €36 and the new agreement. The test transaction rolled back. |

### Private export bounds

An isolated website had 1,000 distinct list products for a synthetic buyer. When only 44 were visible as standalone products, the full export returned those 44. After making all 1,000 test SKUs visible, two pages had 20 distinct products each and no duplicates. The authenticated complete CSV had 1,000 unique products with exact four-decimal prices and no merchant notes. Filtering by one SKU returned one match. Adding a 1,001st eligible product blocked the complete export without a partial file.

One local service measurement on an Apple M2 took 523 ms to collect and serialize 1,000 prices after two page reads. This excludes Magento startup and network time. It is a sample from a single process, with no concurrency or production latency guarantee. The [buyer guide](my-prices.md) documents the product, row and candidate limits.

## Earlier reference run for 0.4.0-alpha.1

Run these additional scripts in an isolated copy of the store. They commit real transactions. They leave retired, rejected and revoked records in the test database. The first script takes a store view, three different buyers, an exact SKU, an author and a different reviewer. Use a saleable simple product worth at least 10 at quantities one and five, with no existing customer prices for those buyers. The second script takes a website, buyer, SKU and Admin actor. Use a separate customer and product pair with no active terms.

```sh
export PRICING_TEST_DB=disposable_shop
php app/code/KramKit/CustomerSpecificPricing/Test/Integration/price-lists.php "$PWD" 1 123 124 125 EXAMPLE-SIMPLE 7 8
php app/code/KramKit/CustomerSpecificPricing/Test/Integration/renewals.php "$PWD" 1 124 EXAMPLE-OTHER 7
```

| Check | Observed result |
|---|---|
| Upgrade | Six individual agreements created on 0.3.0-alpha.1 survived the schema upgrade. Schema and data checks passed. Magento compiled dependencies and deployed English Admin assets. |
| Automation | 463 PHP tests and 2,310 assertions passed with PHPUnit notices and deprecations treated as failures. Four JavaScript tests passed. All 23 Magento XML files passed schema validation. |
| Integration | Standalone pricing, variants, ERP delivery, price lists and bulk renewals passed 13, 25, 13, 22 and 8 checks respectively. |
| Two-person approval | An author submitted two rows for two accounts in Magento Admin. The author saw the pending state and could not approve. A different administrator published the revision. Two parallel submissions for the same code accepted one draft. Two parallel publication requests accepted one decision. |
| Price changes | Removing a member and increasing terms required acknowledgement. A departing buyer's order submission stopped for review and the quote returned to native pricing. Conversion retained the exact agreement ID and base amount for a shared tier. A retired predecessor blocked its pending replacement. |
| Scope | A renamed SKU stopped receiving the active list price and blocked pending publication. A wrong-case SKU and a mismatched base currency were refused. The same product on another website did not inherit the price. |
| GraphQL | Two assigned accounts received €19 on a standalone item and €13 on a selected child. The child was absent from the standalone query. An unassigned account received no price in either query. A guest request returned HTTP 403. |
| Mass renewal | The Admin preview and scheduled successors changed €24 to €25.20 and a 30% discount to 26.5% with a +5% adjustment. The operator confirmed both increases. A new overlap in the second of two reviewed terms rolled back the first successor and its link. Replayed scheduling failed. |
| Workbench | A customer and SKU filter carried over to shared list history and the active result matched. Selecting two eligible agreements prefilled only their IDs. A −5% adjustment changed €16 to €15.20 and a 30% discount to 33.5%. The Admin confirmed both renewals. |
| Batch limit | One review created 100 successors for alternating fixed and percentage terms. All linked IDs, actors, adjusted values and adjacent times matched. A request for 101 IDs failed. |
| Reports | A seven-day report hid both renewed rows and revealed both links with `--include-renewed`. One thousand shared prices with the same expiry yielded exactly 1,000 distinct lines across 500-row pages. Individual CSV export matched the unrevoked individual count without list rows. |

### A million individual agreements and a shared list

The local test used compiled Magento, an Apple M2, a 96 MiB InnoDB buffer pool and a local MySQL socket. One website held 1,000 synthetic accounts with 1,000 individual fixed prices each. A different 500 accounts shared one active list with 1,000 price rows for the same products. That revision stored 500 membership records and 1,000 price records for 500,000 buyer and SKU combinations. All offers were one base currency unit for one or more units.

Use the subtotal fixture described below with an individual buyer, then pass the shared buyer and list revision ID to the same test. Disable pricing for the baseline, enable it for both priced runs and refresh configuration at each change.

```sh
PRICING_TEST_DB=disposable_shop php -d memory_limit=1G app/code/KramKit/CustomerSpecificPricing/Test/Integration/subtotal.php "$PWD" 3 123
PRICING_TEST_DB=disposable_shop php -d memory_limit=1G app/code/KramKit/CustomerSpecificPricing/Test/Integration/subtotal.php "$PWD" 3 456 7
```

| 100-line subtotal | p50 ms | p95 ms | p99 ms | Pricing reads |
|---|---:|---:|---:|---:|
| Disabled, individual buyer | 2.557 | 2.706 | 2.889 | 0 |
| Enabled, individual buyer | 6.215 | 6.577 | 6.723 | 1 |
| Enabled, shared buyer | 6.229 | 6.397 | 6.494 | 1 |
| Enabled, guest in shared run | 2.598 | 2.748 | 2.781 | 0 |

The test measured 100 collections per case after five warm-ups. A separate instrumented pass counted SQL reads. Buyer subtotals changed from 5,625 to 100, with one marker per line. Guests retained 5,625 and no markers. The p95 of the standalone lookup across 200 warm samples was 2.376 ms for the individual buyer and 2.604 ms for the shared buyer. These single-process measurements exclude HTTP, quote construction, order placement and concurrent traffic. They do not predict production checkout latency.

## Earlier reference run for 0.3.0-alpha.1

To test external delivery, explicitly enable a CLI source such as `atlas` on a disposable website. Supply a dedicated buyer, exact SKU and source. The first numeric argument is the **website ID** in this script. The script commits real transactions, ends by revoking the test agreement and leaves the revision history in the disposable store.

```sh
PRICING_TEST_DB=disposable_shop php app/code/KramKit/CustomerSpecificPricing/Test/Integration/delivery.php "$PWD" 1 123 EXAMPLE-SIMPLE atlas
```

| Check | Observed result |
|---|---|
| Upgrade | Installed 0.2.0-alpha.1, created six agreements, then updated the schema. All six agreements survived. Magento reported the database up to date. Dependency injection compiled and the Admin static assets were deployed. |
| Automated checks | 335 PHP tests with 1,630 assertions passed with PHPUnit notices treated as failures. Four JavaScript tests passed. The standalone, configurable and delivery integration checks passed 13, 25 and 13 checks respectively. |
| Workbench | The 7, 30 and 90 day filters returned 2, 4 and 6 agreements for the test account. The browser showed two in the seven-day window and allowed a reviewed renewal from €24 to €22. Its start equaled the previous exclusive end. Repeated scheduling failed. Correcting either price kept the renewal links. |
| Admin entry points | The product and customer editor buttons opened the corresponding SKU and buyer filters and prefilled the create form. The import page displayed preview controls and batch history. |
| Admin file handling | Multipart HTTP requests validated two rows. A changed file was rejected with zero writes. An identical file was applied, previewed for undo and revoked. The database recorded the authenticated administrator on both rows. |
| ERP delivery | A normalized retry reused the original ID. Conflicting terms, older revisions, changed buyer or SKU, an interruption in active coverage and malformed deliveries failed. An early cancellation blocked a delayed update. A two-key JSON Lines file applied in full and a repeat returned two replays. Two concurrent PHP processes delivered the same revision. One applied it and the other received the identical agreement ID as a replay. |
| REST access | Authenticated Admin requests created, inspected, updated and revoked an agreement. A guest and both customer tokens were denied access. Signed OAuth requests from two isolated Magento integrations verified source binding. The status-only role read receipts but could neither set nor revoke prices. |
| Variant GraphQL | A signed-in customer received €16 for one and €14 for six through the exact parent and child. The other customer received no price. Guest, zero quantity, wrong parent and incorrect case checks passed. |

### CSV limit test

Ten synthetic accounts each had 1,000 distinct eligible simple SKUs. One 10,000-line data file was processed in an isolated local Magento instance on an Apple M2. The table was checked after validation, application and undo. The figures below are single wall-clock observations of service calls, excluding Magento bootstrap, network transfer and fixture generation.

| Stage | Seconds | Outcome |
|---|---:|---|
| Validate | 5.503 | Zero active rows |
| Apply | 5.334 | 10,000 active rows |
| Export | 0.278 | 10,000 data rows |
| Apply undo | 0.162 | Zero active rows, history retained |

## Earlier reference run for 0.2.0-alpha.1

| Check | Result |
|---|---|
| Upgrade | Installed 0.1.0-alpha.1, created ten agreements, then upgraded the schema. All ten remained. Magento reported the database up to date. Dependency injection compiled. Frontend assets deployed for Luma and Hyvä. |
| Automated tests | 205 PHP tests with 971 assertions and four JavaScript tests passed. The standalone integration script passed 13 checks. The variant script passed 25, including saved quote reload and rollback. |
| Pricing | A €30 simple product cost €24 at one unit and €21 from five units. Revocation forced a review, and guest fallback removed the marker. |
| Configurable | A €20 selected child produced €32 for two and €84 for six. The hidden child alone, an unrelated parent and a sibling without a contract returned no private message. Revocation restored native totals. |
| Matrix | The selected child showed €16 at one unit and €14 from five units. An unaffected sibling stayed at €20. |
| Browser | Luma and Hyvä showed €16 then €14 for the selected variant. Category cards showed €24 and €45 alongside the public €30 and €60. Private prices disappeared after logout. The Hyvä cart showed €21 per unit and €126 for six. The test line was removed. |
| GraphQL | A customer POST returned €21 and €45 at quantity six. Guests were denied. A second buyer in the same group received no offers. An incorrect SKU case returned no row. Zero quantity was rejected. Responses disabled storage. |
| Order lifecycle | An offline configurable order retained €84 and its agreement ID on the visible line. A full invoice and an offline credit memo after revocation both retained €84 in merchandise subtotal. The transaction was rolled back. |
| Conversion and coupon | At 1.415 USD per EUR, the product page showed $29.72 per unit. Six units totaled €126 base and $178.32 in the cart. A 10% coupon discounted €12.60 and $17.83. Recollection remained stable. |
| Tax | With a synthetic 20% rate, dual display showed €21.00 excluding and €25.20 including tax for tax-exclusive catalog input. With tax-inclusive input it showed €17.50 and €21.00. Corresponding six-unit row totals were €126/€151.20 and €105/€126. |
| Batch operations | A dry run left no batch. A two-row application, filtered UTF-8 export with private permissions, undo preview, undo and reimport succeeded. Repeated or partial undo failed. Stale or invalid replacement left the old row in place. Valid replacement linked the successor and revoked the original. |

### One million agreements in the earlier run

The local benchmark used an Apple M2, MySQL over a local socket, a 96 MiB InnoDB buffer pool and compiled Magento dependency injection. A dedicated website had 1,000 synthetic customers, each assigned the same 1,000 simple products. Each pair had one active fixed agreement for one base currency unit starting at quantity one. Standard prices were higher. Existing customer data must never be used for this fixture.

To repeat the measurement, prepare the above dataset on a disposable website. Supply the store view ID and one fixture buyer ID. Run once with pricing disabled in that store and once with pricing enabled after refreshing configuration. The script reads the first 100 distinct product IDs, creates in-memory buyer and guest quotes, and checks markers, totals and query counts. It leaves configuration unchanged.

```sh
PRICING_TEST_DB=disposable_shop php -d memory_limit=1G app/code/KramKit/CustomerSpecificPricing/Test/Integration/subtotal.php "$PWD" 1 123
```

| Operation | p50 ms | p95 ms | p99 ms | Agreement reads per subtotal |
|---|---:|---:|---:|---:|
| Lookup of 100 product IDs, enabled run | 1.506 | 2.029 | 2.923 | — |
| Buyer, pricing disabled | 2.739 | 3.004 | 3.148 | 0 |
| Buyer, pricing enabled | 5.582 | 6.099 | 6.355 | 1 |
| Guest, pricing enabled | 2.963 | 4.088 | 4.677 | 0 |

The first lookup in the enabled process took 1.850 ms. The database was already populated and its caches were warm. Lookup percentiles use the following 200 samples. Each subtotal series excludes five warm-ups and reports 100 timed collections using the nearest-rank method. A separate profiled collection counts SQL reads. The eligible subtotal changed from 5,625 to 100. The difference between buyer p95 values was 3.095 ms.

These single-process timings cover the subtotal collector only. They exclude quote construction, full checkout, HTTP, concurrent load and cold database startup. Repeat the checkout, payment and refund checks on the store’s actual theme and payment stack.
