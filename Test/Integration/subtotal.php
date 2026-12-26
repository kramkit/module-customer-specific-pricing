<?php
declare(strict_types=1);

use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use KramKit\CustomerSpecificPricing\Model\Config;
use KramKit\CustomerSpecificPricing\Model\PriceList\Manager;
use KramKit\CustomerSpecificPricing\Model\Pricing\AgreementLookup;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Quote\Api\Data\ShippingAssignmentInterface;
use Magento\Quote\Api\Data\ShippingInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address\Total;
use Magento\Quote\Model\Quote\Address\Total\Subtotal;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || !in_array($argc, [4, 5], true) || (isset($argv[4]) && (!ctype_digit($argv[4]) || (int)$argv[4] < 1)) || !getenv('PRICING_TEST_DB')
    || !ctype_digit($argv[2]) || (int)$argv[2] < 1 || !ctype_digit($argv[3]) || (int)$argv[3] < 1
) {
    throw new RuntimeException('Set PRICING_TEST_DB and supply a disposable Magento root, store view ID buyer ID and optional shared list ID.');
}
require rtrim($argv[1], '/') . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('frontend');
$om->configure($om->get(ConfigLoaderInterface::class)->load('frontend'));
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
if ($db->fetchOne('SELECT DATABASE()') !== getenv('PRICING_TEST_DB')) {
    throw new RuntimeException('The disposable database name must match.');
}
$stores = $om->get(StoreManagerInterface::class);
$stores->setCurrentStore((int)$argv[2]);
$store = $stores->getStore();
$buyer = (int)$argv[3];
$enabled = $om->get(Config::class)->isEnabled((int)$store->getId());
$table = $resource->getTableName(AgreementManager::TABLE_NAME);
$selection = $db->select()->distinct()->from(['a' => $table], ['product_id'])
    ->where('a.website_id = ?', $store->getWebsiteId())
    ->where('a.revoked_at IS NULL')->order('a.product_id ASC')->limit(100);
if (isset($argv[4])) {
    $selection->joinInner(['m' => $resource->getTableName(Manager::MEMBER)], 'm.list_id = a.price_list_id', [])
        ->where('m.customer_id = ?', $buyer)->where('a.price_list_id = ?', (int)$argv[4]);
} else {
    $selection->where('a.customer_id = ?', $buyer);
}
$ids = $db->fetchCol($selection);
if (count($ids) !== 100) {
    throw new RuntimeException('Prepare at least 100 distinct saleable simple products with active agreements.');
}

$percentiles = static function (array $times): array {
    sort($times, SORT_NUMERIC);
    $result = [];
    foreach ([50, 95, 99] as $p) {
        $result['p' . $p . '_ms'] = round($times[(int)ceil(count($times) * $p / 100) - 1], 3);
    }
    return $result;
};
$lookup = $om->get(AgreementLookup::class);
$times = [];
for ($i = 0; $i <= 200; ++$i) {
    $start = hrtime(true);
    $rows = $lookup->active($store, $buyer, $ids);
    $times[] = (hrtime(true) - $start) / 1e6;
    if (count($rows) !== 100) {
        throw new RuntimeException('Every product must have an active agreement in the current currency.');
    }
}
$report = ['enabled' => $enabled, 'first_lookup_ms' => round(array_shift($times), 3), 'lookup' => $percentiles($times)];
$products = $om->get(ProductRepositoryInterface::class);
$collector = $om->get(Subtotal::class);
$collector->setCode('subtotal');
foreach (['buyer', 'guest'] as $identity) {
    $quote = $om->create(Quote::class);
    $quote->setStore($store)->setIsActive(true)->setIsMultiShipping(false);
    if ($identity === 'buyer') {
        $quote->assignCustomer($om->get(CustomerRepositoryInterface::class)->getById($buyer));
    }
    $quote->setCustomerIsGuest($identity === 'guest');
    foreach ($ids as $id) {
        $product = clone $products->getById((int)$id, false, (int)$store->getId());
        if ($product->getTypeId() !== 'simple' || !$quote->addProduct($product, 1) instanceof Quote\Item) {
            throw new RuntimeException('All 100 fixture products must be independently purchasable at quantity one.');
        }
    }
    $items = array_values($quote->getAllVisibleItems());
    if (count($items) !== 100 || $quote->getHasError()) {
        throw new RuntimeException('The test quote must have exactly 100 valid lines.');
    }
    $assignment = $om->create(ShippingAssignmentInterface::class);
    $shipping = $om->create(ShippingInterface::class);
    $shipping->setAddress($quote->getShippingAddress());
    $assignment->setShipping($shipping)->setItems($items);
    $expected = $identity === 'buyer' && $enabled;
    $times = [];
    for ($i = 0; $i < 105; ++$i) {
        $total = $om->create(Total::class);
        $start = hrtime(true);
        $collector->collect($quote, $assignment, $total);
        $duration = (hrtime(true) - $start) / 1e6;
        if ($i >= 5) {
            $times[] = $duration;
        }
        $marked = count(array_filter($items, static fn ($item) => $item->getData('kramkit_price_id')));
        if ($marked !== ($expected ? 100 : 0) || ($expected
            ? (float)$total->getBaseSubtotal() !== 100.0 : (float)$total->getBaseSubtotal() <= 100.0)) {
            throw new RuntimeException('Check fixture unit amounts, eligibility and the resulting subtotal.');
        }
    }
    // Profile a separate pass so instrumentation is outside the timing loop.
    $profiler = $db->getProfiler();
    $profiler->setEnabled(true);
    $profiler->clear();
    $collector->collect($quote, $assignment, $om->create(Total::class));
    $reads = 0;
    foreach ($profiler->getQueryProfiles() ?: [] as $query) {
        if (str_contains($query->getQuery(), $table)) {
            ++$reads;
        }
    }
    $profiler->setEnabled(false);
    if ($reads !== (int)$expected) {
        throw new RuntimeException('Unexpected agreement query count. Check the SQL profiler and pricing plugins.');
    }
    $report[$identity] = $percentiles($times) + [
        'agreement_queries' => $reads, 'base_subtotal' => (float)$total->getBaseSubtotal(),
    ];
}
echo json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
