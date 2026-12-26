# Storefront load and price administration

## Choose where customers see their prices

In **Stores → Configuration → Catalog → Customer-Specific Pricing**, choose the intended store view. Check inherited website and default values before changing a switch.

| Goal | Apply Customer Prices | Show Customer Prices in Catalog | Outcome |
|---|---|---|---|
| Prepare terms before launch | No | Either | Operators can explain prices. The catalog skips the price assets and the cart uses native pricing. |
| Offer customer prices at checkout with minimal catalog work | Yes | No | Cart agreements remain active. The catalog skips private messages, price assets and optional matrix adjustments. My Prices and GraphQL still follow their own controls. |
| Show negotiated offers during browsing | Yes | Yes | Eligible signed-in buyers see private unit prices. The public page and search index keep native prices. |

Clean the configuration, layout, block and full-page caches and purge any external page cache after switching. Check a product page in a fresh guest session, then sign in as a test buyer. Old pages may already have downloaded the script. The product and listing endpoints check the setting again before reading offers.

The display setting defaults to Yes. The main switch defaults to No. If you turn off the main switch, recollect existing carts and review any in-progress orders.

## Plan for peaks

Start with the [measured 1.0.0 results](load-test.md). Track requests per second separately from simultaneous open requests. Two hundred buyers reading pages and occasionally changing quantity produce a different load from two hundred carts recalculating continuously.

- Keep Magento full-page caching enabled for public pages. Keep private catalog POSTs, authenticated GraphQL and cart totals out of any shared cache. Never place account-specific amounts in public HTML.
- If browsing and checkout compete for PHP workers, test the catalog display switch off in a staging store. The cart and order still apply current agreements. Measure the real request mix again, including any headless client requests.
- Watch worker queue depth, busy workers, memory per worker, CPU, database response times and upstream errors. More waiting connections can prevent refusals but cannot increase processing capacity. Confirm memory and CPU headroom before changing worker counts.
- For a high-volume rollout, agree on a response-time target and error budget first. Test longer than the longest expected peak, include active imports, and rehearse recovery using matching code and data snapshots. Count timeouts and incorrect prices as failures.

## What adds work

- **Catalog.** A guest customer section starts no private request. A signed-in hint from Luma or Hyvä allows the script to request an offer without fetching the customer section a second time. Each private POST requires the current Magento session and form key. It checks eligible product cards within 300 pixels of the viewport, combines duplicate IDs and requests at most 50 products at once. A second batch waits for the first. Scrolling through a long list can cause more batches. A browser without IntersectionObserver uses throttled scroll and resize events.
- **Private state.** Leaving or hiding the page clears pending requests and private messages. On return, the endpoint checks the live session before returning any new price. A matching offer or an empty result can be reused for a card during the same visible session. The cart reevaluates agreements when totals are collected.
- **Cart.** The subtotal plugin reads current agreements for eligible products in one query, skipping breaks above the largest eligible line quantity. It checks the applicable quantity per line. If a collector increases a quantity past the batch maximum, the changed line gets a fresh lookup. An eligible customer with no matching terms still needs that lookup. Guests skip it. The normal calculation returns the winner. **Explain a price** also records the reason each candidate did or did not win.
- **Checkout.** For an unmarked cart the submission check looks for current coverage with a limit of one result per source. Carts with a previous agreement marker still get a fresh calculation even after revocation.
- **Demand impact.** A preview covers up to 100 sample rows or recent matching lines. Magento loads product and tier data together and looks up active agreements once per distinct buyer. Each quantity and group is priced separately. Revision checks run before and after the preview. A sample with many different buyers will cost more than one buyer ordering several products.
- **Workbench.** Use a customer ID, exact SKU or website to narrow large result sets. For upcoming starts use **Scheduled**. For renewals choose an expiry window. Filter **Ownership** to separate manual and external agreements. The first page requests one extra result to decide whether to show **Next**. Deep pages can be slower.

## Verify a deployment

Use a disposable store with its own database and test accounts. Keep mail, payments and external integrations isolated. Follow the [reference measurements](verification.md) and [HTTP load test](concurrency.md) for the fixtures and commands. Run the same scenarios with the same data and cache state before and after the upgrade.

1. Check `bin/magento setup:db:status` and the deployed price script. For upgrades from 0.8.0-alpha.1, confirm the two indexes added in 0.9.0-alpha.1. Building indexes consumes storage and can affect writes. Rehearse on a copy of the target database before choosing a maintenance window.
2. Verify a store with catalog display enabled and a second with it disabled. Inspect product, category and search pages. Off means no module price script, stylesheet or marker. With display on, test a guest, a signed-in buyer, another account, back navigation and scrolling under network throttling.
3. Repeatedly collect a 100-line subtotal. Check the price and the agreement marker on every line, including after changing buyer or revoking a term. The reference target is one agreement read for eligible buyers, zero for guests and under 30 ms of additional p95 subtotal time.
4. Compare a 100-product forecast and 100 quantities of a single SKU. Confirm active lookups scale with the number of buyers. Test a group-specific tier against another buyer's private price. Check the before and after source on every line.
5. Measure actual request latency, error rate, cache hit rate and database load during a representative mix of browsing, repricing and imports. Review slow queries for the store's real data distribution. Watch the web server and PHP worker queues as traffic rises. Confirm capacity on the intended infrastructure before launch.
