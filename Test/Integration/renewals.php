<?php
declare(strict_types=1);

use KramKit\CustomerSpecificPricing\Model\Agreement\BulkRenewal;
use KramKit\CustomerSpecificPricing\Model\Agreement\ExpiryReport;
use KramKit\CustomerSpecificPricing\Model\Agreement\ExpirationQueue;
use KramKit\CustomerSpecificPricing\Model\Agreement\Renewal;
use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || $argc !== 6 || !getenv('PRICING_TEST_DB')) {
    throw new RuntimeException('Set PRICING_TEST_DB and supply a disposable Magento root, website ID, buyer ID, SKU and Admin ID.');
}
foreach ([2, 3, 5] as $index) {
    if (!ctype_digit($argv[$index]) || (int)$argv[$index] < 1) {
        throw new RuntimeException('Only positive numeric IDs are allowed.');
    }
}
require rtrim($argv[1], '/') . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$db = $om->get(ResourceConnection::class)->getConnection();
if ($db->fetchOne('SELECT DATABASE()') !== getenv('PRICING_TEST_DB') || $db->getTransactionLevel() !== 0) {
    throw new RuntimeException('Use an independent disposable database with no open transaction.');
}
$manager = $om->get(AgreementManager::class);
$bulk = $om->get(BulkRenewal::class);
$renewal = $om->get(Renewal::class);
$website = (int)$argv[2];
$actor = (int)$argv[5];
$scope = ['website_id' => $website, 'customer_id' => (int)$argv[3], 'sku' => $argv[4]];
$currency = $om->get(StoreManagerInterface::class)->getWebsite($website)->getBaseCurrencyCode();
$terms = $scope + ['currency_code' => $currency, 'reference' => 'Renewal test'];
$fixed = $terms + ['min_qty' => '1', 'price_type' => 'fixed', 'price_value' => '20'];
$discount = $terms + ['min_qty' => '5', 'price_type' => 'percent', 'price_value' => '30'];
$end = gmdate('Y-m-d H:i:s', time() + 2 * 86400);
$nextEnd = gmdate('Y-m-d H:i:s', time() + 32 * 86400);
$report = static fn (bool $all): array => array_column(iterator_to_array(
    $om->get(ExpiryReport::class)->rows($website, 7, $all)
), null, 'agreement_id');
$check = static function (bool $pass, string $label): void {
    if (!$pass) {
        throw new RuntimeException($label);
    }
    echo 'PASS  ' . $label . PHP_EOL;
};
$reject = static function (callable $action, string $label) use ($check): void {
    try {
        $action();
    } catch (LocalizedException) {
        $check(true, $label);
        return;
    }
    throw new RuntimeException($label);
};
$created = [];
try {
    $created[] = $a = $manager->create($fixed + ['ends_at' => $end], $actor);
    $created[] = $b = $manager->create($discount + ['ends_at' => $end], $actor);
    $before = $report(false);
    $check(isset($before[$a], $before[$b]), 'Both expiring terms need attention.');
    $review = $bulk->preview("$b, $a", $nextEnd, '+5');
    $check($review['increases'] === 2, 'Fixed and percentage prices both increase.');
    // Simulate another transaction committing a conflicting price after the operator reviewed the batch.
    $created[] = $conflict = $manager->create($discount + ['starts_at' => $end], $actor);
    $count = count($manager->search($scope));
    $reject(fn () => $renewal->scheduleMany($review['reviews'], $actor), 'A late overlap at the second tier is rejected.');
    $check(count($manager->search($scope)) === $count && !$db->getTransactionLevel()
        && empty($manager->search(['agreement_id' => $a])[0]['current_successor_id']),
        'The first insert and link rolled back with the second failure.');
    $manager->revoke($conflict, $actor);
    array_pop($created);
    $review = $bulk->preview("$a $b", $nextEnd, '+5');
    $linked = $renewal->scheduleMany($review['reviews'], $actor);
    array_push($created, ...array_values($linked));
    foreach ([$a => '21.0000', $b => '26.5000'] as $id => $expected) {
        $row = $manager->search(['agreement_id' => $linked[$id]])[0];
        $check((int)$row['renews_id'] === $id && $row['starts_at'] === $end && $row['ends_at'] === $nextEnd
            && $row['price_value'] === $expected && (int)$row['created_by'] === $actor,
            'Successor #' . $linked[$id] . ' has adjacent dates, correct terms, actor and predecessor.');
    }
    $open = $report(false);
    $all = $report(true);
    $check(!isset($open[$a]) && !isset($open[$b])
        && $all[$a]['current_successor_id'] === $linked[$a] && $all[$b]['current_successor_id'] === $linked[$b],
        'The expiry report hides covered agreements by default and can reveal both links.');
    $queue = $om->get(ExpirationQueue::class);
    $check($queue->summary($website, 7)['counts']['total'] === count($open),
        'The digest excludes both scheduled renewals and agrees with the CLI report.');
    $reject(fn () => $renewal->scheduleMany($review['reviews'], $actor), 'A repeated write cannot duplicate successors.');
} finally {
    foreach (array_reverse($created) as $id) {
        $manager->revoke($id, $actor);
    }
}

// Isolate UTC edges, pagination and source selection from the committed renewal lifecycle above.
$resources = $om->get(ResourceConnection::class);
$table = $resources->getTableName(AgreementManager::TABLE_NAME);
$now = time();
$utc = static fn(int $offset) => gmdate('Y-m-d H:i:s', $now + $offset);
$seven = 7 * 86400;
$before = $queue->summary($website, 7, true, $now)['counts'];
$db->beginTransaction();
try {
    $create = static fn(int $qty, int $end, ?int $start = null) => $manager->create([
        'min_qty' => (string)$qty, 'ends_at' => $utc($end), 'starts_at' => isset($start) ? $utc($start) : null,
    ] + $fixed, $actor);
    $create(1, 0);
    $create(2, $seven + 1);
    $create(3, $seven, 3600);
    $create(4, $seven, 0);
    $check($queue->summary($website, 7, true, $now)['counts']['total'] === $before['total'] + 1,
        'A price starting now and ending at the cutoff counts. Expired, future and later prices do not.');
    $external = $create(5, 3600);
    $db->update($table, ['external_source' => 'example'], ['agreement_id = ?' => $external]);
    $externalPage = $queue->page($website, 7, 'external', 1, false);
    $check($externalPage['counts']['external'] === $before['external'] + 1
        && in_array($external, array_column($externalPage['rows'], 'agreement_id'), true),
        'An externally owned agreement appears in its own filter.');
    $code = 'test-' . bin2hex(random_bytes(6));
    foreach ([1 => 'active', 2 => 'pending'] as $revision => $status) {
        $db->insert($resources->getTableName('kramkit_price_list'), [
            'website_id' => $website, 'currency_code' => $currency, 'code' => $code, 'name' => 'Test list',
            'revision' => $revision, 'status' => $status, 'member_count' => 1, 'row_count' => 1,
            'created_at' => $utc(-3600), 'created_by' => $actor,
        ]);
        $list = $db->lastInsertId();
        $row = $create(5 + $revision, 7200);
        $db->update($table, ['customer_id' => null, 'price_list_id' => $list, 'list_sku' => $scope['sku']],
            ['agreement_id = ?' => $row]);
    }
    $full = $queue->page($website, 7, 'all', 1, true);
    $limited = $queue->page($website, 7, 'all', 1, false);
    $check($full['counts']['shared'] === $before['shared'] + 1 && $limited['counts']['shared'] === 0
        && $limited['counts']['total'] === $full['counts']['total'] - $full['counts']['shared']
        && !array_filter(array_column($limited['rows'], 'price_list_id')),
        'Only active shared prices count. Restricted roles see neither their rows nor their counts.');
    $reject(fn() => $queue->page($website, 7, 'shared', 1, false), 'Restricted roles cannot request shared rows.');
    foreach (range(8, 36) as $qty) {
        $create($qty, 10800);
    }
    $first = $queue->page($website, 7, 'all', 1, true);
    $pages = [];
    for ($number = 1; $number <= $first['pages']; ++$number) {
        $page = $queue->page($website, 7, 'all', $number, true);
        array_push($pages, ...$page['rows']);
    }
    $check(count($first['rows']) === 25 && $first['counts']['total'] === count($pages)
        && $pages === array_values($report(false)), 'All pages agree with the CLI, including ties across pages.');
    $check($queue->page($website, 7, 'manual', PHP_INT_MAX, true)['rows'] !== [],
        'A page beyond the end falls back to the final nonempty page.');
} finally {
    $db->rollBack();
}
$check(!$db->getTransactionLevel() && $queue->summary($website, 7, true, $now)['counts'] === $before,
    'Temporary queue fixtures have been removed.');
