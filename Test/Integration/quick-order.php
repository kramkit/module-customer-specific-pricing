<?php
declare(strict_types=1);

use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use KramKit\CustomerSpecificPricing\Model\Config;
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

if (PHP_SAPI !== 'cli' || $argc !== 6 || !getenv('PRICING_TEST_DB')
    || !ctype_digit($argv[2]) || !ctype_digit($argv[3]) || min((int)$argv[2], (int)$argv[3]) < 1
    || $argv[4] === $argv[5] || strpbrk($argv[4] . $argv[5], ",\"\r\n\t") !== false
) {
    throw new RuntimeException('Set PRICING_TEST_DB and supply a disposable Magento root, store ID, buyer and two plain SKUs.');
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
[$a, $b] = array_slice($argv, 4);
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
    foreach ([[$a, '1', '12.3457'], [$a, '5', '9'], [$b, '2', '11']] as [$sku, $min, $amount]) {
        $ids[] = $agreements->create($scope + ['sku' => $sku, 'min_qty' => $min, 'price_value' => $amount], 0);
    }
    $invalid = $review("$a,1\n$b,1");
    $check($invalid['token'] === '' && $invalid['review']['total'] === null
        && $invalid['review']['items'][1]['error'] !== '', 'A missing qualifying tier blocks every item.');
    $initial = $review("sku,qty\n$a,2\n$b,2");
    $check($initial['review']['total'] === '46.7000' && !$checkout->getQuote()->getAllItems(),
        'Review of two offers leaves the cart empty.');
    $second = $review("$a\t2\n$b\t2");
    $reject($initial['token'], 'A later sheet supersedes the previous confirmation.');
    $order->confirm($buyer, $second['token']);
    $reject($second['token'], 'Replaying confirmation cannot add duplicate lines.');
    $quoteId = (int)$checkout->getQuote()->getId();
    $table = $resources->getTableName('quote_item');
    $items = $db->select()->from($table, ['sku', 'qty', 'base_row_total', 'kramkit_price_id'])
        ->where('quote_id = ?', $quoteId)->where('parent_item_id IS NULL');
    $saved = $db->fetchAssoc($items);
    $check(count($saved) === 2 && (float)$saved[$a]['base_row_total'] === 24.7
        && (float)$saved[$b]['base_row_total'] === 22.0 && (int)$saved[$b]['kramkit_price_id'] === $ids[2],
        'Both rows are saved with the reviewed totals and agreement provenance.');
    $more = $review("$a,3\n$b,1");
    $first = $more['review']['items'][0];
    $check($first['existing'] === '2' && $first['quantity'] === '5' && $first['unit_price'] === '9.0000'
        && $more['review']['total'] === '78.0000', 'Combined quantities unlock the next price tier.');
    $order->confirm($buyer, $more['token']);
    $saved = $db->fetchAssoc($items);
    $check(count($saved) === 2 && (float)$saved[$a]['qty'] === 5.0 && (float)$saved[$b]['qty'] === 3.0
        && (int)$saved[$a]['kramkit_price_id'] === $ids[1] && (float)$saved[$a]['base_row_total'] === 45.0
        && (float)$saved[$b]['base_row_total'] === 33.0, 'Magento merges both lines and charges the new break.');
    $stale = $review("$a,1\n$b,1");
    $agreements->revoke($ids[1], 0);
    $reject($stale['token'], 'Revoking a winning price invalidates an outstanding review.');
    $check($saved === $db->fetchAssoc($items), 'A rejected confirmation leaves every stored cart line unchanged.');
} finally {
    $session->clearStorage();
    $checkout->clearStorage();
    $db->rollBack();
}
$check(!$db->fetchOne($carts) && !$agreements->search($filters, 1), 'No test cart or agreement remains.');
ob_end_flush();
