<?php
declare(strict_types=1);

use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use KramKit\CustomerSpecificPricing\Model\PriceList\Forecast;
use KramKit\CustomerSpecificPricing\Model\PriceList\Impact;
use KramKit\CustomerSpecificPricing\Model\PriceList\Manager;
use KramKit\CustomerSpecificPricing\Model\Pricing\Simulator;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || $argc !== 6 || !getenv('PRICING_TEST_DB')
    || count(array_filter(array_slice($argv, 2), static fn ($id) => ctype_digit($id) && (int)$id > 0)) !== 4
) {
    throw new RuntimeException('Set PRICING_TEST_DB and supply the test root, store, two buyers and pending list ID.');
}
require rtrim($argv[1], '/') . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
if ($db->fetchOne('SELECT DATABASE()') !== getenv('PRICING_TEST_DB') || $db->getTransactionLevel() !== 0) {
    throw new RuntimeException('Use a disposable database with no open transaction.');
}
[$storeId, $first, $second, $id] = array_map('intval', array_slice($argv, 2));
$stores = $om->get(StoreManagerInterface::class);
$original = $stores->getStore()->getId();
$buyers = $om->get(CustomerRepositoryInterface::class);
$group = (int)$buyers->getById($first)->getGroupId();
$list = $om->get(Manager::class)->detail($id);
$sku = $list['rows'][0]['sku'];
$product = (int)$list['rows'][0]['product_id'];
$tiers = $resource->getTableName('catalog_product_entity_tier_price');
if (array_diff([$first, $second], $list['customer_ids']) || (int)$buyers->getById($second)->getGroupId() === $group
    || $db->fetchOne($db->select()->from($tiers, 'value_id')->where('entity_id = ?', $product)->limit(1))
) {
    throw new RuntimeException('Use the performance fixture with two assigned groups and a first SKU without tier prices.');
}
$forecast = $om->get(Forecast::class);
$impact = $om->get(Impact::class);
$simulator = $om->get(Simulator::class);
$check = static function (bool $pass, string $message): void {
    if (!$pass) {
        throw new RuntimeException($message);
    }
    echo "PASS  $message\n";
};
$db->beginTransaction();
try {
    $db->insert($tiers, [
        'entity_id' => $product, 'all_groups' => 0, 'customer_group_id' => $group,
        'qty' => 5, 'value' => '0.8000', 'website_id' => 0,
    ]);
    $om->get(AgreementManager::class)->create([
        'website_id' => $list['website_id'], 'customer_id' => $second, 'sku' => $sku,
        'currency_code' => $list['currency_code'], 'min_qty' => '2', 'price_type' => 'fixed', 'price_value' => '0.90',
    ], 0);
    $csv = "customer_id,sku,qty,occurrences\n";
    $rows = [];
    foreach ([[$first, 5], [$second, 5], [$first, 1], [$second, 1], [$first, 2], [$second, 2]] as [$buyer, $units]) {
        $rows[] = ['customer_id' => $buyer, 'sku' => $sku, 'qty' => (string)$units];
        $csv .= $buyer . ',"' . str_replace('"', '""', $sku) . '",' . $units . ",1\n";
    }
    $batch = $simulator->catalogBatch($storeId, $rows);
    $result = $forecast->run($id, $list['snapshot'], $storeId, 'sample', 30, $csv);
    $check($stores->getStore()->getId() === $original, 'Batch emulation restores the original store.');
    $check(array_column($result['rows'], 'after_source') === ['native', 'other', 'this_list', 'this_list', 'this_list', 'other'],
        'Group tiers, individual prices and pending list prices remain separate.');
    foreach ($rows as $index => $row) {
        $buyer = $row['customer_id'];
        $qty = $row['qty'];
        $single = $impact->run($id, $list['snapshot'], $storeId, $buyer, $sku, $qty);
        $check($batch[$buyer][$sku][$qty] === $simulator->catalog($storeId, $buyer, $sku, $qty),
            'Batched and single native prices match on line ' . ($index + 1) . '.');
        foreach (['before', 'after'] as $side) {
            $check($result['rows'][$index][$side] === number_format($single[$side]['price'], 4, '.', '')
                && $result['rows'][$index][$side . '_source'] === $single[$side]['source'],
                'Single-line ' . $side . ' price and source match on line ' . ($index + 1) . '.');
        }
    }
    try {
        $forecast->run($id, $list['snapshot'], $storeId, 'sample', 30, $csv . "$first,UNKNOWN-TEST-SKU,1,1\n");
        throw new RuntimeException('Invalid demand was accepted.');
    } catch (LocalizedException $error) {
        $check(str_contains($error->getMessage(), 'row 8'), 'An invalid SKU rejects the batch at its original row.');
    }
} finally {
    $db->rollBack();
}
