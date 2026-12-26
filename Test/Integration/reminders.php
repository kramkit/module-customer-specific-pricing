<?php
declare(strict_types=1);

use KramKit\CustomerSpecificPricing\Model\Agreement\ExpirationQueue;
use KramKit\CustomerSpecificPricing\Model\Reminder\Digest;
use KramKit\CustomerSpecificPricing\Model\Reminder\Ledger;
use KramKit\CustomerSpecificPricing\Model\Reminder\Mailer;
use KramKit\CustomerSpecificPricing\Model\Reminder\Settings;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

$database = getenv('PRICING_TEST_DB');
if (PHP_SAPI !== 'cli' || $argc !== 3 || !$database || !ctype_digit($argv[2])
    || (int)$argv[2] < 1 || (int)$argv[2] > 65535
) {
    throw new RuntimeException('Set PRICING_TEST_DB and supply a disposable Magento root and a positive website ID.');
}

require rtrim($argv[1], '/') . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$resources = $om->get(ResourceConnection::class);
$db = $resources->getConnection();
if ($db->fetchOne('SELECT DATABASE()') !== $database || $db->getTransactionLevel() !== 0) {
    throw new RuntimeException('Use an independent disposable database with no open transaction.');
}

$websiteId = (int)$argv[2];
$stores = $om->get(StoreManagerInterface::class);
$store = $stores->getWebsite($websiteId)->getDefaultStore();
if (!$store || !(int)$store->getId() || !$store->isActive()) {
    throw new RuntimeException('Choose a disposable test website with an active default store view.');
}

// Record ownership only when the real ledger confirms that this process claimed the row.
$ledger = new class($resources) extends Ledger {
    public ?string $ownedStartedAt = null;

    public function claim(int $websiteId, int $timestamp, int $count): bool
    {
        if (!parent::claim($websiteId, $timestamp, $count)) {
            return false;
        }
        $this->ownedStartedAt = gmdate('Y-m-d H:i:s', $timestamp);
        return true;
    }
};
if ($ledger->latest($websiteId) !== null) {
    throw new RuntimeException('Choose a test website with an empty reminder ledger.');
}

$queue = $om->get(ExpirationQueue::class);
if ($queue->summary($websiteId, 30, true)['counts']['total'] < 1) {
    throw new RuntimeException('The test website needs qualifying price terms that expire within the next 30 days.');
}

$config = new class((int)$store->getId()) implements ScopeConfigInterface {
    public function __construct(private readonly int $storeId)
    {
    }

    public function getValue($path, $scopeType = self::SCOPE_TYPE_DEFAULT, $scopeCode = null): string
    {
        if ($path !== 'system/smtp/disable' || $scopeType !== ScopeInterface::SCOPE_STORE
            || !in_array($scopeCode, [null, $this->storeId], true)
        ) {
            throw new RuntimeException('Unexpected configuration lookup during the reminder test.');
        }
        return '0';
    }

    public function isSetFlag($path, $scopeType = self::SCOPE_TYPE_DEFAULT, $scopeCode = null): bool
    {
        return (bool)$this->getValue($path, $scopeType, $scopeCode);
    }
};
$settings = new class($websiteId) extends Settings {
    public function __construct(private readonly int $websiteId)
    {
    }

    public function get(int $websiteId): ?array
    {
        return $websiteId === $this->websiteId ? ['recipient' => 'pricing@example.com', 'days' => 30, 'hour' => 0] : null;
    }
};
$mailer = new class() extends Mailer {
    public ?RuntimeException $failure = null;
    public array $attempts = [];

    public function __construct()
    {
    }

    public function send(int $websiteId, string $recipient, int $days, array $summary): void
    {
        if ($recipient !== 'pricing@example.com') {
            throw new RuntimeException('The reminder used an unexpected recipient.');
        }
        $this->attempts[] = ['website_id' => $websiteId, 'days' => $days, 'summary' => $summary];
        if ($this->failure !== null) {
            throw $this->failure;
        }
    }
};
$digest = new Digest($stores, $settings, $config, $queue, $ledger, $mailer);
$table = $resources->getTableName('kramkit_price_digest');
$check = static function (bool $pass, string $message): void {
    if (!$pass) {
        throw new RuntimeException($message);
    }
    echo 'PASS  ' . $message . PHP_EOL;
};
$verifyAttempt = static function (array $attempt, array $row, string $status) use ($check, $queue, $websiteId): void {
    $summary = $attempt['summary'];
    $counts = $summary['counts'];
    $timestamp = strtotime($summary['as_of'] . ' UTC');
    $check($timestamp !== false && $attempt['website_id'] === $websiteId && $attempt['days'] === 30
        && array_keys($summary) === ['counts', 'as_of', 'cutoff', 'earliest']
        && array_keys($counts) === ['manual', 'external', 'shared', 'total']
        && $counts['total'] === $counts['manual'] + $counts['external'] + $counts['shared']
        && $summary === $queue->summary($websiteId, 30, true, $timestamp)
        && $counts['total'] > 0 && $summary['earliest'] !== null,
        'The captured digest contains only qualifying website counts and timestamps.');
    $check($row['status'] === $status && $row['started_at'] === $summary['as_of']
        && $row['delivery_day'] === gmdate('Y-m-d', $timestamp)
        && (int)$row['row_count'] === $counts['total'],
        'The ledger records the UTC attempt time, row count, and ' . $status . ' status.');
};

try {
    $db->beginTransaction();
    try {
        $rejected = false;
        try {
            $digest->dispatch($websiteId);
        } catch (LogicException $failure) {
            $rejected = $failure->getMessage() === 'A nonempty digest needs an independent delivery claim.';
        }
        $check($rejected && $ledger->latest($websiteId) === null && !$mailer->attempts,
            'An open transaction blocks the ledger claim before any mail attempt.');
    } finally {
        $db->rollBack();
    }

    $preview = $digest->preview($websiteId);
    $check($preview['status'] === 'due' && $preview['last_attempt'] === null && !isset($preview['recipient'])
        && $ledger->latest($websiteId) === null && !$mailer->attempts,
        'The due preview contains no destination and leaves the ledger empty.');

    $mailer->failure = new RuntimeException('Simulated reminder delivery failure.');
    try {
        $digest->dispatch($websiteId);
        throw new RuntimeException('The simulated delivery failure must propagate.');
    } catch (RuntimeException $failure) {
        if ($failure !== $mailer->failure) {
            throw $failure;
        }
    }
    $failed = $ledger->latest($websiteId);
    $check($failed !== null && count($mailer->attempts) === 1, 'The failed delivery made exactly one attempt.');
    $verifyAttempt($mailer->attempts[0], $failed, 'failed');

    $firstAttempt = strtotime($failed['started_at'] . ' UTC');
    $check($firstAttempt !== false && !$ledger->claim($websiteId, $firstAttempt, (int)$failed['row_count'])
        && $digest->dispatch($websiteId) === 'already_attempted'
        && count($mailer->attempts) === 1 && $ledger->latest($websiteId) === $failed,
        'The ledger rejects a competing same-day claim and the digest suppresses a retry after failure.');

    // Move only this test's failed claim back one UTC day to exercise rollover without changing the clock.
    $previousDay = $firstAttempt - 86400;
    $previousStartedAt = gmdate('Y-m-d H:i:s', $previousDay);
    $updated = $db->update($table, [
        'delivery_day' => gmdate('Y-m-d', $previousDay),
        'started_at' => $previousStartedAt,
    ], [
        'website_id = ?' => $websiteId,
        'delivery_day = ?' => $failed['delivery_day'],
        'started_at = ?' => $ledger->ownedStartedAt,
        'status = ?' => 'failed',
    ]);
    if ($updated === 1) {
        $ledger->ownedStartedAt = $previousStartedAt;
    }
    $check($updated === 1, 'Only the owned failed claim moved to the previous UTC day.');

    $mailer->failure = null;
    $check($digest->dispatch($websiteId) === 'submitted' && count($mailer->attempts) === 2,
        'The next UTC day allows one new submission through the in-memory mailer.');
    $submitted = $ledger->latest($websiteId);
    $check($submitted !== null && $submitted['delivery_day'] > gmdate('Y-m-d', $previousDay),
        'The new submission replaces the previous UTC day in the ledger.');
    $verifyAttempt($mailer->attempts[1], $submitted, 'submitted');
    $check($digest->dispatch($websiteId) === 'already_attempted'
        && count($mailer->attempts) === 2 && $ledger->latest($websiteId) === $submitted,
        'After submission a repeat dispatch also leaves the ledger and mailer untouched.');
} finally {
    if ($ledger->ownedStartedAt !== null) {
        $db->delete($table, [
            'website_id = ?' => $websiteId,
            'started_at = ?' => $ledger->ownedStartedAt,
        ]);
    }
    $check($ledger->latest($websiteId) === null, 'The test website ledger is empty after cleanup.');
}
