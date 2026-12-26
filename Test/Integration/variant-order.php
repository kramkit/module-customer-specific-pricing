<?php
declare(strict_types=1);

use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use KramKit\CustomerSpecificPricing\Model\Config;
use KramKit\CustomerSpecificPricing\Model\PriceBook\Variants;
use KramKit\CustomerSpecificPricing\Model\QuickOrder\Retry;
use KramKit\CustomerSpecificPricing\Model\QuickOrder\Order;
use KramKit\CustomerSpecificPricing\Model\QuickOrder\Sheet;
use Magento\Checkout\Model\Session as Checkout;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || $argc !== 9 || !getenv('PRICING_TEST_DB')
    || !ctype_digit($argv[2]) || !ctype_digit($argv[3]) || min((int)$argv[2], (int)$argv[3]) < 1
    || count(array_unique(array_slice($argv, 4))) !== 5 || strpbrk(implode('', array_slice($argv, 4)), ",\"\r\n\t") !== false
) {
    throw new RuntimeException('Set PRICING_TEST_DB and supply a disposable Magento root, store ID, buyer, parent, two hidden variants, standalone SKU and unrelated parent.');
}
ob_start();
require rtrim($argv[1], '/') . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('frontend');
$om->configure($om->get(ConfigLoaderInterface::class)->load('frontend'));
$resources = $om->get(ResourceConnection::class);
$db = $resources->getConnection();
if ($db->fetchOne('SELECT DATABASE()') !== getenv('PRICING_TEST_DB') || $db->getTransactionLevel() !== 0) {
    throw new RuntimeException('Use an independent disposable database with no open transaction.');
}

$stores = $om->get(StoreManagerInterface::class);
$stores->setCurrentStore((int)$argv[2]);
$buyer = (int)$argv[3];
[$parent, $a, $b, $simple, $other] = array_slice($argv, 4);
$store = $stores->getStore();
$scope = [
    'customer_id' => $buyer, 'website_id' => (int)$store->getWebsiteId(),
    'currency_code' => $store->getBaseCurrencyCode(), 'price_type' => 'fixed',
];
$agreements = $om->get(AgreementManager::class);
$carts = $db->select()->from($resources->getTableName('quote'), 'entity_id')
    ->where('customer_id = ?', $buyer)->where('is_active = 1');
$filters = ['customer_id' => $buyer, 'website_id' => $scope['website_id']];
if (!$om->get(Config::class)->isQuickOrderEnabled((int)$store->getId())
    || $db->fetchOne($carts) || $agreements->search($filters, 1)
) {
    throw new RuntimeException('Enable quick order for a fresh test buyer with no agreements or active carts.');
}

$session = $om->get(Session::class);
$checkout = $om->get(Checkout::class);
$order = $om->get(Order::class);
$sheet = $om->get(Sheet::class);
$review = static fn (string $text): array => $order->review($buyer, $sheet->parse($text));
$check = static function (bool $result, string $message): void {
    if (!$result) {
        throw new RuntimeException($message);
    }
    echo 'PASS  ' . $message . PHP_EOL;
};
$reject = static function (string $token, string $message) use ($order, $buyer): void {
    try {
        $order->confirm($buyer, $token);
    } catch (LocalizedException) {
        echo 'PASS  ' . $message . PHP_EOL;
        return;
    }
    throw new RuntimeException($message);
};

$db->beginTransaction();
try {
    $session->setCustomerDataAsLoggedIn($om->get(CustomerRepositoryInterface::class)->getById($buyer));
    $ids = [];
    foreach ([[$a, '1', '15'], [$a, '5', '10'], [$b, '2', '12'], [$simple, '1', '17']] as [$sku, $min, $amount]) {
        $ids[] = $agreements->create($scope + ['sku' => $sku, 'min_qty' => $min, 'price_value' => $amount], 0);
    }
    $book = $om->get(Variants::class);
    $offers = $book->page($buyer, $parent);
    $items = array_column($offers['items'], null, 'sku');
    $check(count($items) === 2 && $items[$a]['unit_price'] === 15.0 && $items[$b]['unit_price'] === null
        && $items[$a]['breaks'] === [['quantity' => '5', 'unit_price' => 10.0]]
        && $items[$b]['breaks'] === [['quantity' => '2', 'unit_price' => 12.0]],
        'An accessible parent lists negotiated variants including a tier-only variant.');
    $exact = $book->page($buyer, $parent, '2', 0, $b);
    $check(array_column($exact['items'], 'sku') === [$b] && $exact['items'][0]['unit_price'] === 12.0
        && $exact['items'][0]['variant_options'] && $book->page($buyer, $parent, '2', 0, $b . ' ')['items'] === [],
        'The exact child filter keeps the selected parent and returns only the matching option labels.');
    $check($book->page($buyer, $other)['items'] === [] && $book->page($buyer, $simple)['items'] === []
        && $book->page($buyer, $parent . ' ')['items'] === [], 'Unrelated, standalone and inexact parents yield no offers.');
    $header = "sku,qty,parent_sku\n";
    foreach (["$a,2", $header . "$a,2,$other", $header . "$a,2,$parent ", $header . "$simple,2,$parent"] as $text) {
        $bad = $review($text);
        $check($bad['token'] === '' && $bad['review']['total'] === null && $bad['review']['items'][0]['name'] === '',
            'A missing or mismatched parent cannot expose a private offer.');
    }
    $invalid = $review($header . "$a,2,$parent\n$b,1,$parent\n$simple,1,");
    $check($invalid['token'] === '' && $invalid['review']['total'] === null,
        'A variant below its minimum blocks confirmation of the mixed order.');
    $mixed = $header . "$a,2,$parent\n$b,2,$parent\n$simple,1,";
    $initial = $review($mixed);
    $check($initial['review']['total'] === '71.0000' && $initial['token'] !== ''
        && $initial['review']['items'][1]['parent_sku'] === $parent
        && $initial['review']['items'][1]['variant_options'] === $exact['items'][0]['variant_options']
        && !$checkout->getQuote()->getAllItems(),
        'Two variants and one standalone product are priced together without modifying the cart.');
    $order->confirm($buyer, $initial['token']);
    $reject($initial['token'], 'The mixed confirmation cannot be replayed.');
    $quoteId = (int)$checkout->getQuote()->getId();
    $table = $resources->getTableName('quote_item');
    $stored = static function () use ($db, $table, $quoteId): array {
        return $db->fetchAssoc($db->select()->from(['line' => $table], [
            'sku' => new \Magento\Framework\DB\Sql\Expression('COALESCE(child.sku, line.sku)'),
            'qty', 'base_row_total', 'kramkit_price_id', 'product_type', 'product_id',
        ])->joinLeft(['child' => $table], 'child.parent_item_id = line.item_id', ['child_marker' => 'kramkit_price_id'])
            ->where('line.quote_id = ?', $quoteId)->where('line.parent_item_id IS NULL')->order('line.item_id'));
    };
    $saved = $stored();
    $check(count($saved) === 3 && $saved[$a]['product_type'] === 'configurable'
        && $saved[$a]['product_id'] === $saved[$b]['product_id'] && (int)$saved[$a]['kramkit_price_id'] === $ids[0]
        && (int)$saved[$b]['kramkit_price_id'] === $ids[2] && !$saved[$b]['child_marker']
        && (float)$saved[$a]['base_row_total'] === 30.0 && (float)$saved[$b]['base_row_total'] === 24.0
        && (float)$saved[$simple]['base_row_total'] === 17.0,
        'Two distinct selections share a parent product ID and retain separate prices on the visible lines.');
    $more = $review($header . "$a,2,$parent\n$b,1,$parent\n$simple,1,");
    $check($more['review']['items'][0]['existing'] === '2' && $more['review']['items'][0]['quantity'] === '4'
        && $more['review']['items'][1]['quantity'] === '3' && $more['review']['total'] === '130.0000',
        'A second review combines the visible quantities for each selection separately.');
    $suggestion = $more['review']['alternative'];
    $rows = $sheet->parse($suggestion['sheet']);
    $check($suggestion['saving'] === '10.0000' && $suggestion['total'] === '120.0000'
        && $rows[0]['parent_sku'] === $parent && $rows[0]['qty'] === '3' && $rows[1]['parent_sku'] === $parent
        && !isset($rows[2]['parent_sku']), 'A cheaper tier suggests only the extra units and preserves every selection.');
    $revised = $review($suggestion['sheet']);
    $check($revised['review']['total'] === '120.0000', 'The alternative must be reviewed at the projected total.');
    $order->confirm($buyer, $revised['token']);
    $saved = $stored();
    $check(count($saved) === 3 && (float)$saved[$a]['qty'] === 5.0 && (float)$saved[$b]['qty'] === 3.0
        && (int)$saved[$a]['kramkit_price_id'] === $ids[1] && (float)$saved[$a]['base_row_total'] === 50.0
        && (float)$saved[$b]['base_row_total'] === 36.0 && (float)$saved[$simple]['base_row_total'] === 34.0,
        'Magento merges the matching options and saves the reviewed tier without changing its sibling.');
    $stale = $review($mixed);
    $agreements->revoke($ids[2], 0);
    $reject($stale['token'], 'A revoked variant price blocks the entire mixed confirmation.');
    $retry = $om->get(Retry::class)->take($buyer, (int)$store->getId());
    $check($saved === $stored() && $sheet->parse($retry) === $sheet->parse($mixed),
        'Rejected confirmation preserves cart contents and recovers the requested parent and variant SKUs.');
} finally {
    $session->clearStorage();
    $checkout->clearStorage();
    $db->rollBack();
}
$check(!$db->fetchOne($carts) && !$agreements->search($filters, 1), 'No test cart or agreement remains.');
ob_end_flush();
