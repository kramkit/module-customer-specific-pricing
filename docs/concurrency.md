# Concurrent buyer test

## Comparing Magento installations

Test the same carts on two separate, disposable Magento installations. One installation must have no module code, generated interceptors for the module, price tables or module configuration. Install the extension in the second copy. Run that copy once with pricing off and once with it on. Keep Magento, theme, cache policy, products, other extensions, service limits and the client machine the same. Use separate databases and cache directories.

Use `native` for an equal mix of cart requests and anonymous product pages or `cart` for authenticated carts alone. Both use Magento endpoints that exist in the clean installation. The `absent` mode asserts native prices and the absence of the module’s marker. Check the uninstalled state independently before measuring. The harness does not install, remove or configure modules. A disabled price switch still leaves Magento plugins registered.

In addition to full runs per installation, repeat both installations at the same time with half the target load directed to each. Alternate which client starts first. Give each installation its own fixture and warm both applications. Check request counts, response contents and errors before comparing times. Use separate PHP-FPM request durations to distinguish application processing from waiting in a socket queue. See the [1.0.0 results](load-test.md) and measurements by run.

## Earlier reference run for 0.10.0-alpha.1

On a local store with one million individual agreements, 200 simultaneous cart recalculations took seconds. Eight PHP workers had to share the traffic. In two runs with pricing enabled the 95th percentile for a ten-line cart was 5.17 and 6.70 seconds. The disabled run on the same module build also took 4.76 seconds at p95. Use the measurements below to plan tests on the intended infrastructure. This store did not meet a subsecond target for 200 simultaneous carts.

The 0.10.0-alpha.1 pilot used Magento Open Source 2.4.9, PHP 8.4.18 with OPcache and MySQL 8.4.8 on a local socket with a 384 MiB InnoDB buffer pool. Nginx passed production mode to eight PHP-FPM workers. CLI tests used developer mode. The client, database and web server shared an Apple M2 with 16 GB of memory and other workloads. Magento's built-in page cache was warm. Full HTTP timings include queueing and response transfer. They exclude browser rendering, static assets and wide-area network delays. No orders or payments were submitted by the load driver.

The fixture had 200 synthetic buyers, each with five breaks at 1, 5, 10, 20 and 50 units for each of 1,000 products. An additional shared agreement covered 100 buyers. Each authenticated client had a separate token and a saved cart of ten products at quantity one. A separate test covered accounts with no applicable agreements. As a negative control, changing one expected price by €0.01 caused the driver to flag the subtotal and stop that client after its first response.

### Paired measurements inside Magento

Eight concurrent CLI workers each tested 25 active carts. Each worker warmed both settings, alternated the order of the two settings between buyers and timed the subtotal collector on the same cart with pricing enabled and disabled. All 200 pairs matched the expected amounts and agreement marker counts. The difference is calculated per pair before taking percentiles.

| Subtotal collection for 10 lines | Median | p95 |
|---|---:|---:|
| Pricing disabled | 0.86 ms | 5.60 ms |
| Pricing enabled | 3.60 ms | 17.19 ms |
| Added time per pair | 2.53 ms | 12.09 ms |

A separate 100-line shared-list test used five warm-ups followed by 100 subtotal collections per setting. We counted agreement reads in a separate pass. The signed-in buyer triggered one agreement query and had a p95 of 7.38 ms with pricing enabled, versus zero queries and 2.99 ms with it disabled. Guest collections triggered zero agreement queries in either mode. The buyer’s subtotal was 100 with the list and 5,405 without it. See the [verification steps](verification.md) for the subtotal script.

A separate comparison alternated the order of the unrestricted and quantity-limited lookups for the same 200 buyers at quantity one. All 22,000 comparisons returned the same winning agreement and amount. Counts refer to rows returned to PHP. MySQL can examine more rows.

| Products per lookup | Rows returned before → after | Lookup p95 before → after |
|---|---:|---:|
| 10 | 10,100 → 2,100 | 1.152 → 1.001 ms |
| 100 | 100,100 → 20,100 | 5.195 → 3.884 ms |

The Admin expiry summary also improved on this fixture. Restricting the renewal join to positive predecessor IDs allowed MySQL to use the existing renewal index. The estimated row count for that join fell from 996,108 to 2. Across five executions per query, median time fell from 364.18 to 0.52 ms with identical counts and earliest expiry. The distribution of renewal links affects the plan.

### HTTP bursts

Each row below covers three waves per endpoint with pricing enabled. The driver launches up to 25 connections every 10 ms. With 200 clients all cart and offer waves reached 200 simultaneous requests. The fastest guest requests finished during the ramp, giving guest peaks of 192–195.

| Clients per wave | Guest page p95 | Private offers p95 | Cart p95 |
|---:|---:|---:|---:|
| 20 | 96 ms | 283 ms | 397 ms |
| 100 | 571 ms | 1,468 ms | 2,279 ms |
| 200 | 1,025 ms | 3,765 ms | 6,702 ms |

Including three mixed waves of 200, all 3,480 requests passed. Another 40 mixed requests for buyers without agreements passed. The same matrix passed on 0.9.0-alpha.1 with pricing on and off. On that earlier build, 200-cart p95 was 6.30 seconds on and 13.03 seconds off. Variation in host load was large enough to reverse the apparent difference between settings. Use the paired subtotal data to estimate the cost of calculation.

### Matched HTTP scenarios on the new build

Each row represents 600 requests. Mixed traffic was 25% public product pages, 50% authenticated offers and 25% authenticated cart recalculations. The paced test targeted 20 requests per second across 200 client slots. At most five were in flight at once. All 3,600 responses passed.

| Traffic | Pricing | Requests/s | Guest p95 | Offers p95 | Cart p95 |
|---|---|---:|---:|---:|---:|
| Paced mixed | Off | 19.49 | 64 ms | 149 ms | 261 ms |
| Paced mixed | On | 19.52 | 36 ms | 101 ms | 135 ms |
| Cart burst | Off | 46.22 | — | — | 4,761 ms |
| Cart burst | On | 36.26 | — | — | 5,167 ms |
| Mixed burst | Off | 80.90 | 2,056 ms | 2,283 ms | 2,144 ms |
| Mixed burst | On | 43.58 | 3,677 ms | 4,496 ms | 4,854 ms |

A final paced repeat rotated the buyer assignments across waves. All 600 requests passed at 19.59 requests/s, with a peak of six in flight. Guest, offer and cart p95 were 42, 115 and 151 ms respectively.

The enabled and disabled tests ran sequentially. In particular, the mixed burst was slower with pricing enabled. The disabled GraphQL endpoint returns an empty set, while the enabled endpoint evaluates products and returns the buyer's actual prices. Measure this work separately from cart repricing.

### Continuous traffic

Each of 200 clients made eight consecutive requests without a pause between responses. Every client exercised the cart twice, retrieved offers at both quantities twice and visited the product anonymously twice. Each run reached 200 concurrent requests. All 6,400 responses across four runs passed. The driver limited each client to one outstanding request to avoid simultaneous writes to the same cart.

| Run | Pricing | Requests/s | Guest p95 | Offers p95 | Cart p95 |
|---:|---|---:|---:|---:|---:|
| 1 | On | 42.77 | 5.54 s | 6.51 s | 6.39 s |
| 2 | Off | 29.04 | 7.87 s | 9.43 s | 9.31 s |
| 3 | Off | 28.72 | 8.57 s | 10.30 s | 11.42 s |
| 4 | On | 40.65 | 8.29 s | 9.13 s | 8.91 s |

Under continuous saturation, both configurations left customers waiting for seconds. The order of results differed from the mixed bursts. These short tests cannot establish a safe production rate or attribute the throughput difference to pricing. Run longer tests on dedicated hardware, measure queues and choose an acceptable response time before raising traffic.

### Queue limits observed during setup

Submitting all 200 carts at once through a single local PHP-FPM socket produced 64 HTTP 502 responses with pricing enabled and 71 with pricing disabled. Nginx reported refused upstream connections. The local socket backlog limit was 128. For the measurements above, the test server distributed the same eight workers over two sockets of four workers each. An initial unpaced guest test also produced nine connection failures across three waves of 200. The final driver ramps connection starts and records the actual peak. Neither the driver nor the reference upstream retried failures. No production settings were changed.

## Repeat on a disposable store

1. Use an isolated local store with its own database, test customers and outbound integrations disabled. Use a loopback HTTP port between 1024 and 65535 with no redirects. Enable the catalog display switch. Use en_US, a common base and display currency, no tax or cart promotions, standard simple products, no customizable options and a valid German address for postcode 10115.
2. Give each buyer an independent active cart with one unit of every test SKU and no other lines. Prepare short-lived customer tokens. Outside the web root and repository, create a private JSON file using the shape below. Use actual quote item IDs, distinct account tokens and known expected prices. Remove the file and invalidate the tokens after testing.
3. Use PHP CLI with cURL. The driver accepts 1–50 SKUs, 1–400 clients and 1–20 waves or continuous rounds. Supply at least one buyer per client. The `on`, `off` or `absent` argument selects the expected result. Change **Apply Customer Prices** separately, refresh configuration, layout, block and full-page caches and warm both settings equally before measuring.
4. Begin with one buyer. Increase load gradually. Keep the same dataset, cache policy and worker configuration between runs. Record PHP-FPM queue depth, CPU, database load, error count and latency. Stop if the host is overloaded or another workload would be affected.

The `native` map contains the public unit price for each SKU. The `offers` and `volume` maps contain only winning private unit amounts at one and five units respectively. Use an empty object for no wins. Set `page` to the relative URL of an eligible public product.

```json
{
  "store": "default",
  "currency": "EUR",
  "page": "sample.html",
  "native": {"ITEM": 30},
  "buyers": [
    {
      "token": "SYNTHETIC_TOKEN",
      "items": {"ITEM": 901},
      "offers": {"ITEM": 24},
      "volume": {"ITEM": 21}
    }
  ]
}
```

Run from the module root. Set `FIXTURE` to the private file path. The largest examples require 400 prepared buyers. Set `BASELINE_FIXTURE` for the clean copy listening on port 8081 and `FIXTURE` for the installation listening on port 8080. Use unique positive quote item IDs across the entire fixture and distinct buyer tokens. Input is limited to 16 MiB and each HTTP response to 4 MiB.

```sh
php Test/Performance/concurrent.php 8080 cart on 1 1 < "$FIXTURE"
php Test/Performance/concurrent.php 8080 cart on 200 3 < "$FIXTURE"
php Test/Performance/concurrent.php 8080 mixed on 200 3 20 < "$FIXTURE"
php Test/Performance/concurrent.php 8080 mixed on 200 8 continuous < "$FIXTURE"
php Test/Performance/concurrent.php 8081 cart absent 400 2 continuous < "$BASELINE_FIXTURE"
php Test/Performance/concurrent.php 8080 cart on 400 2 continuous < "$FIXTURE"
php Test/Performance/concurrent.php 8081 native absent 400 2 continuous < "$BASELINE_FIXTURE"
php Test/Performance/concurrent.php 8080 native on 400 2 continuous < "$FIXTURE"
```

The optional last argument sets a target dispatch rate of 1–100 requests per second or selects `continuous`. A continuous client submits its next operation immediately after its previous response. A mixed continuous client rotates through cart, offers at one unit, offers at five units and an anonymous product page. Other runs wait for the whole wave to finish.

- `cart` posts to the store's REST `carts/mine/totals-information` service and checks currency, both subtotals and every expected item ID, quantity, unit price and row total.
- `offers` queries `customerSpecificPrices` through GraphQL and checks the complete SKU set, currency, quantity, amounts and private no-store policy.
- `guest` checks the anonymous product form, the expected catalog marker and absence of the English private price message. It does not execute browser JavaScript.
- `native` alternates the cart and guest page. A continuous run with two rounds exercises both operations for each account.
- `mixed` combines all three. The JSON summary includes actual requests per second, peak in-flight requests, per-operation latency percentiles in milliseconds and failure counts. Errors cause a nonzero exit. Verify the expected number of requests even if no errors are printed.
