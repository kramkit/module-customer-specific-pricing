<?php
declare(strict_types=1);

use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use KramKit\CustomerSpecificPricing\Model\PriceBook\Book;
use KramKit\CustomerSpecificPricing\Model\PriceBook\Csv;
use KramKit\CustomerSpecificPricing\Model\PriceList\Impact;
use KramKit\CustomerSpecificPricing\Model\PriceList\Manager;
use KramKit\CustomerSpecificPricing\Model\Pricing\Simulator;
use KramKit\CustomerSpecificPricing\Test\Integration\DemandHistory;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || $argc !== 9 || !getenv('PRICING_TEST_DB')) {
    throw new RuntimeException('Set PRICING_TEST_DB and pass a disposable Magento root, store ID, two buyers, two SKUs, author and reviewer.');
}
foreach ([2, 3, 4, 7, 8] as $index) {
    if (!ctype_digit($argv[$index]) || (int)$argv[$index] < 1) {
        throw new RuntimeException('Supply positive numeric IDs.');
    }
}
[$primary, $other] = array_map('intval', array_slice($argv, 3, 2));
[$sku, $volume] = array_slice($argv, 5, 2);
[$author, $reviewer] = array_map('intval', array_slice($argv, 7, 2));
if ($primary === $other || $author === $reviewer || $sku === $volume || strpbrk($sku . $volume, ',"') !== false) {
    throw new RuntimeException('Use distinct customers, Admin accounts and plain test SKUs.');
}
ob_start();
require rtrim($argv[1], '/') . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('frontend');
$om->configure($om->get(ConfigLoaderInterface::class)->load('frontend'));
$db = $om->get(ResourceConnection::class)->getConnection();
if ($db->fetchOne('SELECT DATABASE()') !== getenv('PRICING_TEST_DB') || $db->getTransactionLevel() !== 0) {
    throw new RuntimeException('Use a separate disposable database with no open transaction.');
}
$stores = $om->get(StoreManagerInterface::class);
$stores->setCurrentStore((int)$argv[2]);
$store = $stores->getStore();
$storeId = (int)$store->getId();
$session = $om->get(Session::class);
$book = $om->get(Book::class);
$lists = $om->get(Manager::class);
$agreements = $om->get(AgreementManager::class);
$simulator = $om->get(Simulator::class);
$impact = $om->get(Impact::class);
$assert = static function (bool $passed, string $message): void {
    if (!$passed) {
        throw new RuntimeException($message);
    }
    echo 'PASS  ' . $message . PHP_EOL;
};
$scope = ['website_id' => (int)$store->getWebsiteId(), 'currency_code' => $store->getBaseCurrencyCode()];
$draft = $active = $direct = null;
try {
    $session->setCustomerDataAsLoggedIn($om->get(CustomerRepositoryInterface::class)->getById($primary));
    $assert($book->page($primary)['items'] === [], 'An enabled, unused buyer starts with an empty book.');
    foreach ([$sku, $volume] as $code) {
        foreach ([$primary, $other] as $buyer) {
            $native = $simulator->run($storeId, $buyer, $code, '10');
            if ($native['native'] < 20 || $native['candidates']) {
                throw new RuntimeException('Select two unpriced buyers with two visible SKUs worth at least 20 for ten units.');
            }
        }
    }
    $direct = $agreements->create($scope + [
        'customer_id' => $primary, 'sku' => $sku, 'min_qty' => '5', 'price_type' => 'fixed',
        'price_value' => '12', 'reference' => 'Private note',
    ], $author);
    $header = "sku,min_qty,price_type,price_value,starts_at,ends_at,reference\n";
    $terms = $scope + ['name' => 'Test list', 'code' => 'book-' . bin2hex(random_bytes(6))];
    $draft = $lists->submit($terms + [
        'customer_ids' => [$primary, $other],
        'csv' => $header . "$sku,1,fixed,10,,,Private note\n$sku,10,fixed,7,,,Volume\n$volume,3,fixed,9,,,Extra\n",
    ], $author);
    $initial = $book->page($primary);
    $assert(count($initial['items']) === 1 && $initial['items'][0]['unit_price'] === null
        && $initial['items'][0]['breaks'] === [['quantity' => '5', 'unit_price' => 12.0]],
        'A pending price list cannot appear in a buyer account.');
    $lists->decide($draft, 'publish', $reviewer, $lists->detail($draft)['snapshot']);
    $active = $draft;
    $draft = null;
    $one = $book->page($primary, '1', '', 0, 1);
    $two = $book->page($primary, '1', '', $one['next_after'], 1);
    $assert($two['next_after'] === null && $one['items'][0]['sku'] !== $two['items'][0]['sku'],
        'Pagination returns two distinct products even when one has several agreements.');
    $line = $book->page($primary, '1', $sku)['items'][0];
    $assert($line['unit_price'] === 10.0 && $line['breaks'] === [['quantity' => '10', 'unit_price' => 7.0]],
        'Only improving breaks are shown.');
    $assert($book->page($primary, '10', $sku)['items'][0]['unit_price'] === 7.0,
        'Reapplying the threshold produces the quoted unit price.');
    $assert($book->page($primary, '1', $volume)['items'][0]['unit_price'] === null,
        'A tier-only offer never implies a current price.');
    $export = $om->get(Csv::class)->render($book->download($primary));
    $assert(substr_count($export, "\r\n") === 5 && !str_contains($export, 'Private note')
        && !str_contains($export, $terms['code']), 'The export contains only buyer-facing prices and tiers.');
    $draft = $lists->submit($terms + [
        'previous_id' => $active, 'customer_ids' => [$primary], 'csv' => $header . "$sku,1,fixed,17,,,Replacement\n",
    ], $author);
    $snapshot = $lists->detail($draft)['snapshot'];
    $preview = $impact->run($draft, $snapshot, $storeId, $primary, $sku, '6');
    $assert($preview['before']['price'] === 10.0 && $preview['after']['price'] === 12.0
        && $preview['after']['source'] === 'other' && $preview['difference'] === 2.0,
        'The proposed increase is limited by the existing individual agreement.');
    $om->get(DemandHistory::class)->verify(
        $draft, $snapshot, $storeId, $primary, $other, $sku,
        $simulator->run($storeId, $primary, $sku, '6')['product_id'], $assert
    );
    $removed = $impact->run($draft, $snapshot, $storeId, $other, $sku, '6');
    $assert($removed['after']['source'] === 'native' && $removed['before']['price'] === 10.0,
        'A departing buyer falls back to Magento pricing.');
    $assert($book->page($primary, '6', $sku)['items'][0]['unit_price'] === 10.0,
        'Running a simulation leaves live prices unchanged.');
    $lists->decide($draft, 'publish', $reviewer, $snapshot, true);
    $active = $draft;
    $draft = null;
    $assert($book->page($primary, '6', $sku)['items'][0]['unit_price'] === $preview['after']['price']
        && $book->page($primary, '6', $volume)['items'] === [],
        'Published results match the preview including the removed SKU.');
    try {
        $impact->run($active, $snapshot, $storeId, $primary, $sku, '6');
        throw new RuntimeException('The old review snapshot must be rejected after publication.');
    } catch (LocalizedException) {
        $assert(true, 'Published revisions cannot be simulated as pending drafts.');
    }
} finally {
    $session->clearStorage();
    if ($draft) {
        $lists->decide($draft, 'reject', $reviewer, $lists->detail($draft)['snapshot']);
    }
    if ($active) {
        $lists->decide($active, 'retire', $reviewer, $lists->detail($active)['snapshot']);
    }
    if ($direct) {
        $agreements->revoke($direct, $author);
    }
}
ob_end_flush();
