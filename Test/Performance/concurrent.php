<?php
declare(strict_types=1);

/**
 * Synchronized bursts, continuous clients or paced requests against a disposable loopback Magento instance.
 * Read short-lived, independent test account tokens and known prices from stdin.
 * No raw URLs, tokens, customer IDs, request bodies or responses are logged.
 */
if (PHP_SAPI !== 'cli' || !in_array($argc, [6, 7], true) || !ctype_digit($argv[1]) || (int)$argv[1] < 1024 || (int)$argv[1] > 65535
    || !in_array($argv[2], ['cart', 'offers', 'guest', 'mixed', 'native'], true)
    || !in_array($argv[3], ['on', 'off', 'absent'], true)
    || !ctype_digit($argv[4]) || (int)$argv[4] < 1 || (int)$argv[4] > 400
    || !ctype_digit($argv[5]) || (int)$argv[5] < 1 || (int)$argv[5] > 20
    || (isset($argv[6]) && $argv[6] !== 'continuous' && (!ctype_digit($argv[6]) || (int)$argv[6] < 1 || (int)$argv[6] > 100))
) {
    throw new RuntimeException('Supply local port, cart/offers/guest/mixed/native, on/off/absent, 1-400 clients, 1-20 waves and optionally continuous or 1-100 requests per second.');
}
$origin = 'http://127.0.0.1:' . (int)$argv[1];
$scenario = $argv[2];
$state = $argv[3];
if ($state === 'absent' && in_array($scenario, ['offers', 'mixed'], true)) {
    throw new RuntimeException('The absent state supports the cart, guest and native scenarios.');
}
$enabled = $state === 'on';
$width = (int)$argv[4];
$waves = (int)$argv[5];
$continuous = ($argv[6] ?? '') === 'continuous';
$rate = !$continuous && isset($argv[6]) ? (int)$argv[6] : null;
$batchSize = $rate === null ? 25 : 1;
$interval = $rate === null ? 10000000 : (int)ceil(1e9 / $rate);
$fixtureLimit = 16 * 1024 * 1024;
$fixtureJson = stream_get_contents(STDIN, $fixtureLimit + 1);
if ($fixtureJson === false || strlen($fixtureJson) > $fixtureLimit) {
    throw new RuntimeException('Read a JSON fixture of at most 16 MiB from stdin.');
}
$fixture = json_decode($fixtureJson, true, 32);
unset($fixtureJson);
if (json_last_error() !== JSON_ERROR_NONE) {
    throw new RuntimeException('Use valid JSON for the loopback fixture.');
}
$buyers = $fixture['buyers'] ?? null;
$native = $fixture['native'] ?? null;
$store = $fixture['store'] ?? null;
$page = $fixture['page'] ?? null;
$currency = $fixture['currency'] ?? null;
unset($fixture);
if (!is_string($store) || !preg_match('/^[a-zA-Z0-9_]+$/D', $store)
    || !is_string($page) || !preg_match('~^[a-z0-9_/-]+\.html$~iD', $page)
    || !is_string($currency) || !preg_match('/^[A-Z]{3}$/D', $currency)
    || !is_array($native) || !$native || count($native) > 50
    || !is_array($buyers) || !array_is_list($buyers) || count($buyers) < $width
) {
    throw new RuntimeException('Use a complete loopback fixture with one buyer per client.');
}
$skus = array_map('strval', array_keys($native));
validatePrices($native);
$tokens = [];
$itemIds = [];
foreach ($buyers as $buyer) {
    $token = $buyer['token'] ?? null;
    $items = $buyer['items'] ?? null;
    if (!is_string($token) || !preg_match('/^[A-Za-z0-9._~+\/=\-]+$/D', $token) || isset($tokens[$token])
        || !is_array($items) || count($items) !== count($native) || array_diff_key($native, $items)
    ) {
        throw new RuntimeException('Use distinct customer tokens and a cart item ID for every native SKU.');
    }
    $tokens[$token] = true;
    foreach ($items as $itemId) {
        if ((!is_int($itemId) && !is_string($itemId))
            || filter_var($itemId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false
            || isset($itemIds[(int)$itemId])
        ) {
            throw new RuntimeException('Use distinct positive cart item IDs across all buyers.');
        }
        $itemIds[(int)$itemId] = true;
    }
    foreach (['offers', 'volume'] as $field) {
        $prices = $buyer[$field] ?? ($enabled ? null : []);
        if (!is_array($prices) || array_diff_key($prices, $native)) {
            throw new RuntimeException('Use only native SKU keys in fixture offer maps.');
        }
        validatePrices($prices);
    }
}
unset($tokens, $itemIds);
$graph = 'query Load($skus: [String!]!, $qty: Float) {customerSpecificPrices(skus: $skus, quantity: $qty)'
    . ' {sku quantity unit_price currency}}';
$cart = ['addressInformation' => ['address' => ['country_id' => 'DE', 'postcode' => '10115']]];

function validatePrices(array $prices): void
{
    foreach ($prices as $sku => $price) {
        if ($sku === '' || !is_numeric($price) || !is_finite((float)$price) || (float)$price < 0) {
            throw new RuntimeException('Use nonempty fixture SKUs and finite, nonnegative prices.');
        }
    }
}

function sameAmount(mixed $actual, mixed $expected): bool
{
    return is_numeric($actual) && is_numeric($expected) && abs((float)$actual - (float)$expected) < 0.00001;
}

/** Verify every returned line, the full response set and the subtotal independently. */
function checkReply(
    string $kind,
    string $body,
    string $headers,
    array $expected,
    string $currency,
    int $qty,
    bool $enabled
): string {
    if ($kind === 'guest') {
        if (!str_contains($body, 'product_addtocart_form')
            || str_contains($body, 'data-kramkit-price-url') !== $enabled
            || str_contains($body, 'Your unit price is ')
        ) {
            return 'guest_page';
        }
        return 'ok';
    }
    $reply = json_decode($body, true);
    if (!is_array($reply) || isset($reply['errors'])) {
        return 'api_error';
    }
    if ($kind === 'offers') {
        if (!preg_match('/^cache-control:.*no-store/im', $headers)) {
            return 'cache_policy';
        }
        $rows = $reply['data']['customerSpecificPrices'] ?? null;
    } else {
        $rows = $reply['items'] ?? null;
        if (($reply['base_currency_code'] ?? null) !== $currency || ($reply['quote_currency_code'] ?? null) !== $currency
            || !sameAmount($reply['subtotal'] ?? null, array_sum($expected))
            || !sameAmount($reply['base_subtotal'] ?? null, array_sum($expected))
        ) {
            return 'cart_total';
        }
    }
    if (!is_array($rows) || count($rows) !== count($expected)) {
        return 'line_count';
    }
    foreach ($rows as $row) {
        $sku = $kind === 'cart' ? ($row['item_id'] ?? '') : ($row['sku'] ?? '');
        if ((!is_int($sku) && !is_string($sku)) || !isset($expected[$sku])) {
            return 'unexpected_sku';
        }
        if ($kind === 'offers') {
            if (($row['currency'] ?? null) !== $currency || !sameAmount($row['quantity'] ?? null, $qty)
                || !sameAmount($row['unit_price'] ?? null, $expected[$sku])
            ) {
                return 'offer_price';
            }
        } elseif (!sameAmount($row['qty'] ?? null, 1)
            || !sameAmount($row['price'] ?? null, $expected[$sku])
            || !sameAmount($row['row_total'] ?? null, $expected[$sku])
        ) {
            return 'cart_line';
        }
        unset($expected[$sku]);
    }
    return 'ok';
}

$times = [];
$failures = [];
$wall = 0.0;
$peaks = [];
$mix = match ($scenario) {
    'mixed' => ['cart', 'offers', 'offers', 'guest'],
    'native' => ['cart', 'guest'],
    default => [$scenario],
};
$makeRequest = static function (int $slot, int $wave) use (
    $buyers, $continuous, $mix, $enabled, $page, $store, $origin, $cart, $graph, $skus, $native
): array {
    // Keep a continuous client on the same account. Rotate the operation after each response.
    $buyer = $buyers[($slot + ($continuous ? 0 : 16 * $wave)) % count($buyers)];
    $kind = $mix[($slot + $wave) % count($mix)];
    $qty = $kind === 'offers' && ($slot + $wave) % 2 === 0 ? 5 : 1;
    $expected = $enabled ? $buyer[$qty === 5 ? 'volume' : 'offers'] : [];
    $path = match ($kind) {
        'guest' => $page,
        'offers' => 'graphql',
        'cart' => 'rest/' . $store . '/V1/carts/mine/totals-information',
    };
    $handle = curl_init($origin . '/' . $path);
    $response = (object)['raw' => ''];
    curl_setopt_array($handle, [
        CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 45, CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_WRITEFUNCTION => static function (CurlHandle $handle, string $chunk) use ($response): int {
            $size = strlen($chunk);
            if (strlen($response->raw) + $size > 4 * 1024 * 1024) {
                return 0;
            }
            $response->raw .= $chunk;
            return $size;
        },
    ]);
    if ($kind !== 'guest') {
        $payload = $kind === 'cart' ? $cart : [
            'query' => $graph, 'variables' => ['skus' => $skus, 'qty' => $qty],
        ];
        curl_setopt_array($handle, [
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $buyer['token'], 'Content-Type: application/json',
                'Store: ' . $store, 'Expect:'],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
        ]);
    }
    if ($kind === 'cart') {
        $lines = [];
        foreach ($expected + $native as $sku => $amount) {
            $lines[(int)$buyer['items'][$sku]] = $amount;
        }
        $expected = $lines;
    }
    return [$handle, [$kind, $expected, $qty, $slot, $wave, $response]];
};

for ($wave = 0; $wave < ($continuous ? 1 : $waves); ++$wave) {
    $multi = curl_multi_init();
    $requests = [];
    $start = hrtime(true);
    $sent = $peak = 0;
    $nextLaunch = $start;
    do {
        // Pace new TCP connections to stay within local accept queues. Never retry failed requests.
        if ($sent < $width && hrtime(true) >= $nextLaunch) {
            $end = min($width, $sent + $batchSize);
            while ($sent < $end) {
                [$handle, $check] = $makeRequest($sent++, $wave);
                $requests[spl_object_id($handle)] = $check;
                if (curl_multi_add_handle($multi, $handle) !== CURLM_OK) {
                    throw new RuntimeException('Failed to add a local connection.');
                }
            }
            $nextLaunch = hrtime(true) + $interval;
        }
        if (curl_multi_exec($multi, $running) !== CURLM_OK) {
            throw new RuntimeException('HTTP client failed to dispatch the wave.');
        }
        $peak = max($peak, $running);
        $added = false;
        while ($event = curl_multi_info_read($multi)) {
            $handle = $event['handle'];
            $id = spl_object_id($handle);
            [$kind, $expected, $qty, $slot, $round, $response] = $requests[$id];
            $info = curl_getinfo($handle);
            $times[$kind][] = $info['total_time'] * 1000;
            if ($event['result'] !== CURLE_OK || $info['http_code'] !== 200) {
                $status = 'http_' . $info['http_code'] . '_curl_' . $event['result'];
            } else {
                $status = checkReply(
                    $kind,
                    substr($response->raw, $info['header_size']),
                    substr($response->raw, 0, $info['header_size']),
                    $expected,
                    $currency,
                    $qty,
                    $enabled
                );
            }
            if ($status !== 'ok') {
                $key = $kind . '_' . $status;
                $failures[$key] = ($failures[$key] ?? 0) + 1;
            }
            curl_multi_remove_handle($multi, $handle);
            unset($requests[$id], $handle, $response);
            if ($continuous && !$failures && $round + 1 < $waves) {
                [$next, $check] = $makeRequest($slot, $round + 1);
                $requests[spl_object_id($next)] = $check;
                if (curl_multi_add_handle($multi, $next) !== CURLM_OK) {
                    throw new RuntimeException('Failed to continue a local client.');
                }
                $added = true;
            }
        }
        if ($added) {
            continue;
        }
        $timeout = $sent === $width ? 0.25 : max(0, $nextLaunch - hrtime(true)) / 1e9;
        if ($running && curl_multi_select($multi, $timeout) < 0) {
            usleep(1000);
        } elseif (!$running && $sent < $width) {
            usleep((int)($timeout * 1e6));
        }
    } while ($added || $running || $sent < $width);
    $peaks[] = $peak;
    $wall += (hrtime(true) - $start) / 1e9;
    curl_multi_close($multi);
    if ($requests) {
        throw new RuntimeException('Some HTTP responses were never accounted for.');
    }
    if ($failures) {
        break;
    }
}

$sample = [];
$total = 0;
foreach ($times as $kind => $values) {
    sort($values, SORT_NUMERIC);
    $total += count($values);
    $sample[$kind] = ['count' => count($values)];
    foreach ([50, 95, 99, 100] as $pct) {
        $sample[$kind]['p' . $pct . '_ms'] = round($values[(int)ceil(count($values) * $pct / 100) - 1], 2);
    }
}
echo json_encode([
    'enabled' => $enabled, 'state' => $state, 'scenario' => $scenario, 'clients' => $width, 'requests' => $total,
    'continuous' => $continuous, 'target_rps' => $rate, 'peak_in_flight' => $peaks, 'rps' => round($total / $wall, 2), 'latency' => $sample, 'errors' => (object)$failures,
], JSON_THROW_ON_ERROR) . PHP_EOL;
exit($failures || $total !== $width * $waves ? 1 : 0);
