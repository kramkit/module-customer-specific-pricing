<?php
declare(strict_types=1);

use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use KramKit\CustomerSpecificPricing\Model\Sync\ContractWriter;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || $argc !== 6 || !getenv('PRICING_TEST_DB')
    || !ctype_digit($argv[2]) || (int)$argv[2] < 1 || !ctype_digit($argv[3]) || (int)$argv[3] < 1
) {
    throw new RuntimeException('Set PRICING_TEST_DB and supply a disposable Magento root, website ID, buyer ID, SKU and allowed CLI source.');
}
require rtrim($argv[1], '/') . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$db = $om->get(ResourceConnection::class)->getConnection();
if ($db->fetchOne('SELECT DATABASE()') !== getenv('PRICING_TEST_DB') || $db->getTransactionLevel() !== 0) {
    throw new RuntimeException('Use an independent disposable database with no open transaction.');
}
$writer = $om->get(ContractWriter::class);
$manager = $om->get(AgreementManager::class);
$key = ['website_id' => (int)$argv[2], 'external_source' => $argv[5], 'external_id' => 'test-' . bin2hex(random_bytes(8))];
$website = $om->get(StoreManagerInterface::class)->getWebsite($key['website_id']);
$event = $key + [
    'operation' => 'upsert', 'revision' => 1, 'customer_id' => (int)$argv[3], 'sku' => $argv[4],
    'currency_code' => $website->getBaseCurrencyCode(), 'min_qty' => '7', 'price_type' => 'fixed', 'price_value' => '8.5',
];
$cancel = $key + ['operation' => 'revoke', 'revision' => 3];
$check = static function (bool $pass, string $message): void {
    if (!$pass) {
        throw new RuntimeException($message);
    }
    echo 'PASS  ' . $message . PHP_EOL;
};
$rejected = static function (callable $action, string $message): void {
    try {
        $action();
    } catch (LocalizedException) {
        echo 'PASS  ' . $message . PHP_EOL;
        return;
    }
    throw new RuntimeException($message);
};
$agreement = static fn (int $id): array => $manager->search(['agreement_id' => $id], 1)[0];
$writer->deliver([$event], false);
try {
    $writer->status($key);
    throw new RuntimeException('Preview persisted a revision.');
} catch (NoSuchEntityException) {
    echo 'PASS  Preview left no revision.' . PHP_EOL;
}
$first = $writer->deliver([$event], true)[0];
try {
    $retry = $writer->deliver([['price_value' => '8.5000'] + $event], true)[0];
    $check($retry->getResult() === 'replayed' && $retry->getAgreementId() === $first->getAgreementId(),
        'Equivalent delivery reused the first agreement.');
    $rejected(fn () => $writer->deliver([['price_value' => '7'] + $event], true), 'Conflicting revision rejected.');
    $rejected(fn () => $manager->revoke($first->getAgreementId(), 0), 'Manual revocation blocked.');
    $update = ['revision' => 2, 'price_value' => '7'] + $event;
    $rejected(fn () => $writer->deliver([$update, $cancel], true), 'Duplicate key in one delivery rejected.');
    $bad = ['external_id' => $key['external_id'] . '-two', 'price_value' => '0'] + $event;
    $rejected(fn () => $writer->deliver([$update, $bad], true), 'Invalid second event rejected.');
    $rejected(fn () => $writer->deliver([['starts_at' => gmdate('Y-m-d H:i:s', time() + 86400)] + $update], true),
        'A future start cannot interrupt active coverage.');
    $check($writer->status($key)->getRevision() === 1 && $agreement($first->getAgreementId())['revoked_at'] === null,
        'Failed deliveries preserved the original version and price.');
    $second = $writer->deliver([$update], true)[0];
    $check((int)$agreement($second->getAgreementId())['replaces_id'] === $first->getAgreementId()
        && $agreement($first->getAgreementId())['revoked_at'] !== null, 'New terms replaced exactly one predecessor.');
    $rejected(fn () => $writer->deliver([$event], true), 'Older revision refused.');
} finally {
    $writer->deliver([$cancel], true);
}
$check($writer->deliver([$cancel], true)[0]->getResult() === 'replayed'
    && $agreement($second->getAgreementId())['revoked_at'] !== null, 'Cancellation replay left the agreement revoked.');
$other = ['external_id' => $key['external_id'] . '-early'];
$check($writer->deliver([$other + $cancel], true)[0]->getAgreementId() === null, 'Early cancellation recorded.');
$rejected(fn () => $writer->deliver([$other + $event], true), 'Delayed terms cannot undo the cancellation.');
