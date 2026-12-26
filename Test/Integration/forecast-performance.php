<?php
declare(strict_types=1);

use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use KramKit\CustomerSpecificPricing\Model\PriceList\Forecast;
use KramKit\CustomerSpecificPricing\Model\PriceList\Manager;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;

if (PHP_SAPI !== 'cli' || $argc !== 5 || !getenv('PRICING_TEST_DB')
    || count(array_filter(array_slice($argv, 2), static fn ($id) => ctype_digit($id) && (int)$id > 0)) !== 3
) {
    throw new RuntimeException('Set PRICING_TEST_DB and supply a disposable Magento root, store, buyer and pending list ID.');
}
require rtrim($argv[1], '/') . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
if ($db->fetchOne('SELECT DATABASE()') !== getenv('PRICING_TEST_DB')) {
    throw new RuntimeException('The disposable database name must match.');
}
[$store, $buyer, $id] = array_map('intval', array_slice($argv, 2));
$list = $om->get(Manager::class)->detail($id);
$skus = array_values(array_unique(array_column($list['rows'], 'sku')));
if (count($skus) < 100 || !in_array($buyer, $list['customer_ids'], true)) {
    throw new RuntimeException('Use a 100-product replacement list for this buyer. Set active prices to 1 and pending prices to 2.');
}

$forecast = $om->get(Forecast::class);
$table = $resource->getTableName(AgreementManager::TABLE_NAME);
$profiler = $db->getProfiler();
$report = [];
foreach (['products', 'quantities'] as $scenario) {
    $csv = "customer_id,sku,qty,occurrences\n";
    foreach (range(0, 99) as $i) {
        $sku = str_replace('"', '""', $skus[$scenario === 'products' ? $i : 0]);
        $qty = $scenario === 'products' ? 1 : $i + 1;
        $csv .= "$buyer,\"$sku\",$qty,1\n";
    }
    $times = [];
    $profiler->setEnabled(false);
    // One warm-up, five measured passes, one separately profiled pass.
    for ($i = 0; $i < 7; ++$i) {
        if ($i === 6) {
            $profiler->clear();
            $profiler->setEnabled(true);
        }
        $start = hrtime(true);
        $result = $forecast->run($id, $list['snapshot'], $store, 'sample', 30, $csv);
        $time = (hrtime(true) - $start) / 1e6;
        if ($i > 0 && $i < 6) {
            $times[] = $time;
        }
        if (count($result['rows']) !== 100 || $result['summary']['increases'] !== 100
            || $result['summary']['difference'] !== ($scenario === 'products' ? '100.0000' : '5050.0000')
        ) {
            throw new RuntimeException('Unexpected total. Check fixture amounts and competing prices.');
        }
        foreach ($result['rows'] as $row) {
            if ($row['before'] !== '1.0000' || $row['after'] !== '2.0000'
                || $row['before_source'] !== 'this_list' || $row['after_source'] !== 'this_list'
            ) {
                throw new RuntimeException('A line price or winning source differs from the fixture.');
            }
        }
    }
    $profiles = $profiler->getQueryProfiles() ?: [];
    $profiler->setEnabled(false);
    $lookups = 0;
    foreach ($profiles as $query) {
        $sql = $query->getQuery();
        if (str_contains($sql, $table) && str_contains($sql, 'shared_source')) {
            ++$lookups;
        }
    }
    sort($times, SORT_NUMERIC);
    $report[$scenario] = [
        'median_ms' => round($times[2], 3), 'queries' => count($profiles), 'active_lookups' => $lookups,
    ];
}
echo json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
if (array_column($report, 'active_lookups') !== [1, 1]) {
    throw new RuntimeException('Expected one active agreement lookup per buyer per forecast.');
}
