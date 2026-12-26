<?php
declare(strict_types=1);

/**
 * Disposable database only. Run with PRICING_TEST_DB and these arguments:
 * Magento root, store ID, direct-only buyer ID, shared-only buyer ID, unassigned buyer ID, exact SKU.
 * The SKU must be website-linked and have current direct coverage for the first buyer,
 * current shared-list coverage for the second, and no coverage for the third, in base currency.
 * Buyers must be distinct and eligible under the configured customer-sharing scope.
 * The script temporarily revokes the matching fixture agreements inside a rolled-back transaction.
 */

use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use KramKit\CustomerSpecificPricing\Model\Pricing\AgreementLookup;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || $argc !== 7 || !getenv('PRICING_TEST_DB') || $argv[6] === '') {
    throw new RuntimeException('Set PRICING_TEST_DB and supply a disposable Magento root, store ID, three buyer IDs and exact SKU.');
}
foreach (array_slice($argv, 2, 4) as $id) {
    if (!ctype_digit($id) || (int)$id < 1) {
        throw new RuntimeException('Store and buyer IDs must be positive integers.');
    }
}
$buyers = array_map('intval', array_slice($argv, 3, 3));
if (count(array_unique($buyers)) !== 3) {
    throw new RuntimeException('Use three distinct fixture buyers.');
}
require rtrim($argv[1], '/') . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('frontend');
$om->configure($om->get(ConfigLoaderInterface::class)->load('frontend'));
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
if ($db->fetchOne('SELECT DATABASE()') !== getenv('PRICING_TEST_DB') || $db->getTransactionLevel() !== 0) {
    throw new RuntimeException('Use the intended disposable database with no existing transaction.');
}
$stores = $om->get(StoreManagerInterface::class);
$stores->setCurrentStore((int)$argv[2]);
$store = $stores->getStore();
$productId = (int)$db->fetchOne($db->select()->from(
    $resource->getTableName('catalog_product_entity'),
    ['entity_id']
)->where('CAST(sku AS BINARY) = CAST(? AS BINARY)', $argv[6]));
if ($productId < 1) {
    throw new RuntimeException('The exact fixture SKU must exist.');
}
$lookup = $om->get(AgreementLookup::class);
if (!method_exists($lookup, 'hasActive')) {
    throw new RuntimeException('Refresh the installed module with the checkout existence lookup before running this test.');
}
$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo 'PASS  ' . $message . PHP_EOL;
};
$at = time();
$direct = $lookup->active($store, $buyers[0], [$productId], $at)[$productId] ?? [];
$shared = $lookup->active($store, $buyers[1], [$productId], $at)[$productId] ?? [];
$unassigned = $lookup->active($store, $buyers[2], [$productId], $at);
if (!$direct || !$shared || $unassigned
    || array_filter($direct, static fn (array $row): bool => $row['price_list_id'] !== null)
    || array_filter($shared, static fn (array $row): bool => $row['price_list_id'] === null)
) {
    throw new RuntimeException('Prepare current direct-only, shared-only and unassigned buyers for the exact SKU and store.');
}
$profiler = $db->getProfiler();
$wasEnabled = $profiler->getEnabled();
$db->beginTransaction();
try {
    $profiler->setEnabled(true);
    foreach ([$buyers[0] => true, $buyers[1] => true, $buyers[2] => false] as $buyer => $expected) {
        $profiler->clear();
        $check($lookup->hasActive($store, $buyer, [$productId, $productId], $at) === $expected,
            'Existence lookup matches active coverage for buyer ' . $buyer . '.');
        $queries = $profiler->getQueryProfiles() ?: [];
        $check(count($queries) === 1, 'Each valid probe executes exactly one database query.');
        $sql = $queries[0]->getQuery();
        $check(!preg_match('/\bORDER\s+BY\b/i', $sql)
            && !str_contains($sql, 'price_value')
            && preg_match_all('/\bLIMIT\s+1\b/i', $sql) === 3,
            'The real query uses bounded existence branches and omits sorting and price payloads.');
    }
    $profiler->setEnabled(false);
    foreach ([$buyers[0] => $direct, $buyers[1] => $shared] as $buyer => $rows) {
        $minimum = (float)min(array_column($rows, 'min_qty'));
        foreach ([$minimum - 0.0001, $minimum - 0.00004, $minimum, $minimum + 0.1] as $quantity) {
            $eligible = array_values(array_filter($rows, static fn (array $row): bool =>
                bccomp(number_format($quantity, 4, '.', ''), (string)$row['min_qty'], 4) >= 0
            ));
            $limited = $lookup->active($store, $buyer, [$productId], $at, $quantity);
            $check(($limited[$productId] ?? []) === $eligible,
                'The quantity bound matches four-place pricing and preserves the eligible break order.');
        }
    }
    $profiler->setEnabled(true);
    $profiler->clear();
    $check(!$lookup->hasActive($store, 0, [$productId], $at)
        && !$lookup->hasActive($store, $buyers[0], [], $at), 'Guest and empty probes return no coverage.');
    $check(!$profiler->getQueryProfiles(), 'Guest and empty probes execute no database query.');
    $ids = array_map('intval', array_column(array_merge($direct, $shared), 'agreement_id'));
    $db->update(
        $resource->getTableName(AgreementManager::TABLE_NAME),
        ['revoked_at' => gmdate('Y-m-d H:i:s', $at)],
        ['agreement_id IN (?)' => $ids]
    );
    foreach (array_slice($buyers, 0, 2) as $buyer) {
        $check(!$lookup->hasActive($store, $buyer, [$productId], $at)
            && !$lookup->active($store, $buyer, [$productId], $at),
            'A repeated probe sees revoked fixture coverage for buyer ' . $buyer . '.');
    }
} finally {
    $profiler->setEnabled($wasEnabled);
    $db->rollBack();
}
$check($db->getTransactionLevel() === 0
    && $lookup->hasActive($store, $buyers[0], [$productId], $at)
    && $lookup->hasActive($store, $buyers[1], [$productId], $at),
    'The transaction is closed and both fixture sources are restored.');
