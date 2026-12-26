# Customer-Specific Pricing 1.0.0 under concurrent traffic

## What the results mean

The eight-worker store was too slow for 200 or 400 simultaneous cart recalculations. Removing the module still left customers waiting for seconds. At a target of 20 requests per second, the 400-client mixed browsing run with pricing enabled reached a cart p95 of 590.8 ms. This rate put at most 10 requests in flight across the three paced tests. It represents staggered activity. The continuous cart runs reached the full 400 concurrent requests.

All 16,000 measured HTTP responses in the final comparison passed validation. The cart check compared every expected item ID, unit amount, quantity, row amount and both subtotals. The offer check compared every expected SKU, currency, quantity, price and no-store response policy. The guest check examined the product form and visibility of price markup. No requests were retried.

### Whole-store response times

The table gives the time within which 95% of cart responses completed, including waiting for available PHP workers. **Absent** used a separate installation with no pricing extension. **Off** kept the extension installed with Apply Customer Prices disabled. **On** applied current negotiated prices. Each continuous client made two consecutive requests. In the browsing mix, each performed one cart request and one anonymous product page request.

| Workload | Absent | Off | On |
|---|---:|---:|---:|
| 200 simultaneous carts | 9.88 s | 5.88 s | 9.53 s |
| 400 simultaneous carts | 19.58 s | 7.96 s | 20.91 s |
| 400 clients, equal mix of browsing and carts | 15.40 s | 4.94 s | 14.34 s |
| 400 client slots, same mix at 20 requests/s | 0.65 s | 0.07 s | 0.59 s |

The separate personal-price scenario used 400 clients for four consecutive rounds. Each client checked one cart, the prices of ten products at one and five units, and one public product page. The run reached 400 simultaneous requests with cart p95 6.73 s and GraphQL offer p95 6.66 s. A store without the module has no corresponding personal-price API.

### Repeat measurements

Later in the same session, after a change in other activity on the host, the same tests ran again in a different order. These are separate observations. Treat the variation as a reason to benchmark with realistic traffic on a dedicated staging system. No configuration changes were made to improve the repeat timings.

| Workload | Cart p95 absent | Cart p95 on |
|---|---:|---:|
| 200 simultaneous carts | 8.81 s | 13.22 s |
| 400 simultaneous carts | 14.49 s | 19.17 s |
| Equal mix at 20 requests/s | 244.0 ms | 257.2 ms |

### Side-by-side comparison

To reduce the influence of other activity on the shared host, the two installations also ran at the same time against the same pool of eight workers. Both used the same set of synthetic buyers in their own databases. The client count below is **per installation**. Each client sent four requests. The PHP columns show worker execution time for cart requests, excluding the wait to reach a worker.

| Clients per installation | Cart p95 absent | Cart p95 on | PHP p95 absent | PHP p95 on |
|---|---:|---:|---:|---:|
| 100, cart only | 6.92 s | 7.86 s | 432.5 ms | 398.4 ms |
| 200, cart only | 18.56 s | 18.70 s | 499.2 ms | 520.8 ms |
| 200, browsing and cart mix | 16.22 s | 16.35 s | 614.1 ms | 650.2 ms |

The machine also ran unrelated workloads. The order of the fastest and slowest configurations varied. These measurements do not establish a production capacity limit or a guaranteed speedup. See the per-run CSV for actual peaks, throughput, p50, p95, p99 and PHP-FPM timings. Blank cells indicate a different scenario or an unavailable split. The personal-price scenario contains two kinds of POST, so its PHP cart timing is omitted.

## Isolating the cost of price calculation

Paired CLI processes loaded the same 400 saved ten-line carts on the absent and enabled installations. Each buyer had two warm-ups and three measured subtotal collections per installation. We alternated which installation went first and compared the median of the three collections per buyer. Each pass checked individual line totals, the agreement marker and the subtotal. The difference below is computed for each pair before taking percentiles. This excludes HTTP, payment, shipping, database connection setup and queueing.

| Ten-line subtotal | p50 | p95 | p99 |
|---|---:|---:|---:|
| Absent | 0.439 ms | 0.909 ms | 1.169 ms |
| On | 1.906 ms | 3.744 ms | 4.525 ms |
| Paired difference | 1.371 ms | 3.206 ms | 3.689 ms |

A separate 100-line shared-list quote used five warm-ups and 100 timed collections. Its p95 was 6.915 ms with pricing on and 2.741 ms with it switched off. There was one agreement query for an enabled buyer and none for a guest. The resulting subtotals were 100 and 5,405 respectively.

### Old and new agreement queries

Both algorithms ran on the same local database in alternating order. Each query included direct and shared terms. All 48,000 product comparisons matched in eligible rows, precedence, winning agreement and amount. Session counters on a buyer with a shared term showed zero temporary tables and zero SQL sort rows for the new query in all four cases. The earlier query created one temporary table and sorted 11, 21, 101 or 501 rows respectively. Price precedence now runs per product in PHP when multiple rows compete.

| Products | Quantity | Buyer pairs | 0.10.0-alpha.1 lookup p95 | 1.0.0 lookup p95 |
|---:|---:|---:|---:|---:|
| 10 | 1 | 400 | 0.746 ms | 0.696 ms |
| 10 | 5 | 400 | 0.695 ms | 0.638 ms |
| 100 | 1 | 200 | 2.725 ms | 2.631 ms |
| 100 | 50 | 200 | 3.831 ms | 3.655 ms |

## Setup and limits

- The host was an Apple M2 with 16 GB of memory. Magento Open Source 2.4.9 ran in HTTP production mode on Nginx, PHP 8.4.18 with OPcache and MySQL 8.4.8 with a 512 MiB buffer pool. Four local sockets shared eight PHP-FPM workers. Both installations used the same upstream, warmed built-in page caches and separate application directories and databases.
- Both copies had 400 matching active carts and 4,000 matching lines. The active fixture included 400 buyers × 500 products × five quantity breaks at 1, 5, 10, 20 and 50 units. Half of the test buyers also had a lower shared price on one SKU. Additional accounts and lists used for integration checks were outside the load cohort.
- The first setup attempts encountered a session configuration conflict and missing redeployed static files in the disposable control store. The restored control database also lacked recurring triggers and had unrelated schema differences. We corrected the worker configuration, applied Magento setup to both copies, deployed the control assets again and repeated the full comparison. Both final databases had 93 triggers. The only table and column differences were the six pricing tables and two trace columns. Earlier timings and setup failures are excluded from the measured runs.
- Clients dispatched up to 25 connections every 10 ms during the initial burst. Continuous clients sent the next request immediately after the previous response. The tests covered the Magento REST totals endpoint, anonymous HTML and private GraphQL. They excluded static assets, browser rendering, checkout submissions and live gateways. A separate browser navigation timed out under load. Its GET was excluded from the cart-only PHP samples. The HTTP success count is specific to the driver.
- See the [test procedure](concurrency.md), [deployment guidance](performance.md) and [functional checks](verification.md). Use a dedicated staging copy and repeat with the intended rate, cache behavior, server capacity and checkout mix before production.
