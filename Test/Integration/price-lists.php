<?php
declare(strict_types=1);

use KramKit\CustomerSpecificPricing\Model\Agreement\BulkRenewal;
use KramKit\CustomerSpecificPricing\Model\Agreement\ExpiryReport;
use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use KramKit\CustomerSpecificPricing\Model\PriceList\Manager;
use KramKit\CustomerSpecificPricing\Model\Pricing\AgreementLookup;
use KramKit\CustomerSpecificPricing\Model\Pricing\Simulator;
use KramKit\CustomerSpecificPricing\Plugin\CheckoutReview;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item\ToOrderItem;
use Magento\Quote\Model\QuoteManagement;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || $argc !== 9 || !getenv('PRICING_TEST_DB')) {
    throw new RuntimeException('Set PRICING_TEST_DB and supply a disposable Magento root, store ID, three buyer IDs, SKU, author ID and reviewer ID.');
}
foreach ([2, 3, 4, 5, 7, 8] as $i) {
    if (!ctype_digit($argv[$i]) || (int)$argv[$i] < 1) {
        throw new RuntimeException('Only positive numeric IDs are allowed.');
    }
}
ob_start();
require rtrim($argv[1], '/') . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('frontend');
$om->configure($om->get(ConfigLoaderInterface::class)->load('frontend'));
$db = $om->get(ResourceConnection::class)->getConnection();
if ($db->fetchOne('SELECT DATABASE()') !== getenv('PRICING_TEST_DB') || $db->getTransactionLevel() !== 0) {
    throw new RuntimeException('Use an independent disposable database with no open transaction.');
}
$stores = $om->get(StoreManagerInterface::class);
$storeId = (int)$argv[2];
$stores->setCurrentStore($storeId);
$store = $stores->getStore();
$website = (int)$store->getWebsiteId();
[$first, $second, $outside] = array_map('intval', array_slice($argv, 3, 3));
$sku = $argv[6];
$author = (int)$argv[7];
$reviewer = (int)$argv[8];
if ($author === $reviewer || count(array_unique([$first, $second, $outside])) !== 3 || strpbrk($sku, ',"') !== false) {
    throw new RuntimeException('Use distinct buyers, two distinct administrators and a plain test SKU.');
}
$lists = $om->get(Manager::class);
$individual = $om->get(AgreementManager::class);
$simulator = $om->get(Simulator::class);
$price = static fn (int $buyer, string $qty = '1'): array => $simulator->run($storeId, $buyer, $sku, $qty);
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
foreach ([$first, $second, $outside] as $buyer) {
    $base = $price($buyer, '5');
    if (!$base['enabled'] || $base['native'] < 10 || $base['candidates']) {
        throw new RuntimeException('Enable pricing and use three unpriced buyers and a simple product worth at least 10.');
    }
}
$product = $om->get(ProductRepositoryInterface::class)->get($sku, false, $storeId, true);
$expiry = gmdate('Y-m-d H:i:s', time() + 2 * 86400);
$header = "sku,min_qty,price_type,price_value,starts_at,ends_at,reference\n";
$data = [
    'code' => 'pilot-' . bin2hex(random_bytes(6)), 'website_id' => $website,
    'currency_code' => $store->getBaseCurrencyCode(), 'name' => 'São Paulo', 'customer_ids' => [$first, $second],
    'csv' => $header . "$sku,1,fixed,7,,$expiry,Standard\n$sku,5,fixed,5,,$expiry,Volume\n",
];
$expires = static fn (): array => array_column(iterator_to_array(
    $om->get(ExpiryReport::class)->rows($website, 7)
), 'agreement_id');
$pending = $active = $direct = null;
try {
    $pending = $lists->submit($data, $author);
    $detail = $lists->detail($pending);
    $snapshot = $detail['snapshot'];
    [$single, $volume] = array_map('intval', array_column($detail['rows'], 'agreement_id'));
    $check($detail['can_publish'] && count($detail['rows']) === 2 && !$price($first)['candidates']
        && !in_array($single, $expires(), true), 'Pending terms do not enter pricing or expiry reports.');
    $reject(fn () => $lists->submit($data, $author), 'Only one pending revision is allowed.');
    $reject(fn () => $lists->decide($pending, 'publish', $author, $snapshot), 'An author cannot self-publish.');
    $reject(fn () => $lists->decide($pending, 'publish', $reviewer, 'stale'), 'A stale snapshot is refused.');
    $lists->decide($pending, 'publish', $reviewer, $snapshot);
    $active = $pending;
    $pending = null;
    $reject(fn () => $lists->decide($active, 'publish', $reviewer, $snapshot), 'Publication cannot be replayed.');
    $check($price($first)['agreement_id'] === $single && $price($second, '5')['agreement_id'] === $volume
        && $price($second)['price_list_id'] === $active && in_array($volume, $expires(), true),
        'Both members share the same revision with quantity breaks and expiry coverage.');
    $check(!$price($outside)['candidates']
        && !$om->get(AgreementLookup::class)->active($store, 0, [(int)$product->getId()]),
        'Guests and unassigned accounts receive no candidates.');
    $history = static fn (int $buyer, string $filter, string $state): array =>
        $lists->search(1, $website, $data['code'], $buyer, $filter, $state);
    $check(count($history($first, $sku, 'active')) === 1 && !$history($outside, $sku, 'active')
        && !$history($first, $sku, 'pending') && !$history($first, $sku . ' ', 'active'),
        'History filters match exact SKU, buyer and state without duplicating quantity breaks.');
    $check(!$individual->search(['agreement_id' => $single]), 'List rows stay out of individual searches.');
    $reject(fn () => $individual->revoke($single, $author), 'Individual revocation cannot touch list terms.');
    $reject(fn () => $om->get(BulkRenewal::class)->preview((string)$single, '2099-01-01 00:00:00', ''),
        'A list row cannot be renewed individually.');
    $direct = $individual->create([
        'website_id' => $website, 'customer_id' => $first, 'sku' => $sku, 'currency_code' => $data['currency_code'],
        'price_type' => 'fixed', 'price_value' => '7', 'min_qty' => '1',
    ], $author);
    $check($price($first)['agreement_id'] === $direct && $price($first, '5')['agreement_id'] === $volume,
        'An individual tie wins at equal quantity and a lower list amount still wins.');
    $quote = $om->create(Quote::class);
    $quote->setStore($store)->setIsActive(true)->setIsMultiShipping(false);
    $quote->assignCustomer($om->get(CustomerRepositoryInterface::class)->getById($second))->setCustomerIsGuest(false);
    $item = $quote->addProduct(clone $product, 5);
    $check($item instanceof Quote\Item, 'The SKU is purchasable.');
    $quote->setTotalsCollectedFlag(false)->collectTotals();
    $line = $om->get(ToOrderItem::class)->convert($item);
    $check((float)$line->getBaseRowTotal() === 25.0 && (int)$line->getData('kramkit_price_id') === $volume,
        'Quote conversion retains the exact shared price row and amount.');
    $revision = ['previous_id' => $active, 'customer_ids' => [$first], 'csv' => $header . "$sku,1,fixed,8,,,Revised\n"] + $data;
    $pending = $lists->submit($revision, $author);
    $review = $lists->detail($pending);
    $check($review['changes']['higher_rows'] === 2 && $review['changes']['removed_customers'] === [$second]
        && $price($second)['agreement_id'] === $single, 'Review flags the increase, removed tier and departing buyer.');
    $reject(fn () => $lists->decide($pending, 'publish', $reviewer, $review['snapshot']),
        'Risky changes require acknowledgement.');
    $lists->decide($pending, 'publish', $reviewer, $review['snapshot'], true);
    $old = $active;
    $active = $pending;
    $pending = null;
    $check($lists->detail($old)['status'] === 'superseded' && !in_array($single, $expires(), true)
        && !$price($second)['candidates'] && $price($first)['agreement_id'] === $direct,
        'A revision swaps membership and terms atomically while retaining individual coverage.');
    $reject(fn () => $om->get(CheckoutReview::class)->beforeSubmit($om->get(QuoteManagement::class), $quote),
        'A changed subtotal stops checkout for review.');
    $check(!$item->getData('kramkit_price_id') && (float)$quote->getBaseSubtotal() >= 50,
        'The departing buyer returns to native pricing.');
    $reject(fn () => $lists->submit($revision, $author), 'A draft based on a superseded revision cannot overwrite it.');
    $pending = $lists->submit(['previous_id' => $active] + $data, $author);
    $lists->decide($pending, 'reject', $reviewer, $lists->detail($pending)['snapshot']);
    $check($lists->detail($pending)['status'] === 'rejected' && !$price($second)['candidates'],
        'Rejecting the next draft keeps the active revision intact.');
    $pending = null;
} finally {
    if ($pending && $lists->detail($pending)['status'] === 'pending') {
        $lists->decide($pending, 'reject', $reviewer, $lists->detail($pending)['snapshot']);
    }
    if ($active) {
        $lists->decide($active, 'retire', $reviewer, $lists->detail($active)['snapshot']);
    }
    if ($direct) {
        $individual->revoke($direct, $author);
    }
}
$check(!$price($first)['candidates'] && !$price($second)['candidates'], 'Retirement and revocation clear test coverage.');
ob_end_flush();
