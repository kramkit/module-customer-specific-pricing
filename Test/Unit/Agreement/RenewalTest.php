<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Agreement;

use KramKit\CustomerSpecificPricing\Model\Agreement\InputValidator;
use KramKit\CustomerSpecificPricing\Model\Agreement\Renewal;
use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\SelectRenderer;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RenewalTest extends TestCase
{
    private const PREVIOUS = [
        'agreement_id' => '12', 'website_id' => '2', 'customer_id' => '17', 'product_id' => '9',
        'sku' => 'Child-Ü', 'currency_code' => 'EUR', 'min_qty' => '1.2500', 'price_type' => 'fixed',
        'price_value' => '18.0000', 'starts_at' => '2098-01-01 12:00:00', 'ends_at' => '2099-01-01 12:00:00',
        'reference' => 'Contract-Ü', 'revoked_at' => null, 'external_source' => null
    ];
    private const CHANGES = [
        'price_type' => 'percent', 'price_value' => '15', 'ends_at' => '2099-02-01 12:00:00', 'reference' => 'New-Ü'
    ];
    private const SUCCESSOR = [
        'website_id' => 2, 'customer_id' => 17, 'sku' => 'Child-Ü', 'currency_code' => 'EUR', 'min_qty' => '1.2500',
        'price_type' => 'percent', 'price_value' => '15.0000', 'starts_at' => '2099-01-01 12:00:00',
        'ends_at' => '2099-02-01 12:00:00', 'reference' => 'New-Ü'
    ];

    private Mysql $connection;
    private AgreementManager $manager;
    private Renewal $renewal;
    private array $events = [];
    private int $transactionLevel = 0;

    protected function setUp(): void
    {
        $this->connection = $this->createPartialMock(Mysql::class, [
            'select', 'quote', 'fetchRow', 'fetchOne', 'getTransactionLevel', 'beginTransaction', 'commit', 'rollBack', 'update'
        ]);
        $this->connection->method('select')->willReturnCallback(fn () => new Select($this->connection, new SelectRenderer([])));
        $this->connection->method('quote')->willReturnCallback(static fn ($value) => "'" . $value . "'");
        $this->connection->method('getTransactionLevel')->willReturnCallback(fn () => $this->transactionLevel);
        foreach (['beginTransaction' => 'begin', 'commit' => 'commit', 'rollBack' => 'rollback'] as $method => $event) {
            $this->connection->method($method)->willReturnCallback(function () use ($event) {
                $this->events[] = $event;
                $this->transactionLevel += $event === 'begin' ? 1 : -1;
                return $this->connection;
            });
        }
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnCallback(static fn ($name) => 'p_' . $name);
        $this->manager = $this->createMock(AgreementManager::class);
        $this->renewal = new Renewal($resource, $this->manager, new InputValidator());
    }

    public function testPreviewUsesTheExactReviewedScopeAndNormalizesSuccessorTerms(): void
    {
        $this->manager->expects(self::once())->method('search')->with(['agreement_id' => 12], 1)->willReturn([self::PREVIOUS]);
        $this->manager->expects(self::never())->method('create');
        $this->connection->expects(self::never())->method('beginTransaction');
        self::assertSame(self::SUCCESSOR, $this->renewal->preview(12, self::CHANGES, $this->snapshot()));
        self::assertSame([], $this->events);
    }

    public function testRenewalLocksCustomerFirstPreservesPredecessorAndCommitsSuccessorLink(): void
    {
        $this->prepareRecords(self::PREVIOUS);
        $this->manager->expects(self::once())->method('create')->with(self::SUCCESSOR, 7)->willReturnCallback(function () {
            self::assertSame(1, $this->transactionLevel);
            $this->events[] = 'create';
            return 13;
        });
        $this->connection->expects(self::once())->method('update')->willReturnCallback(function ($table, $values, $where) {
            $this->events[] = 'link';
            self::assertSame('p_kramkit_customer_price', $table);
            self::assertSame(['renews_id' => 12], $values);
            self::assertSame(13, $where['agreement_id = ?']);
            self::assertSame(9, $where['product_id = ?']);
            self::assertSame(17, $where['customer_id = ?']);
            self::assertSame(2, $where['website_id = ?']);
            self::assertSame('EUR', $where['currency_code = ?']);
            self::assertSame('1.2500', $where['min_qty = ?']);
            self::assertSame(self::PREVIOUS['ends_at'], $where['starts_at = ?']);
            return 1;
        });
        self::assertSame(13, $this->renewal->schedule(12, self::CHANGES, 7, $this->snapshot()));
        self::assertSame([
            'begin', 'scope-read', 'customer-lock', 'agreement-lock', 'product-lock', 'successor-lock', 'create', 'link', 'commit'
        ], $this->events);
    }

    #[DataProvider('unavailableRows')]
    public function testUnavailablePredecessorNeverCreatesSuccessor(array $changed): void
    {
        $this->prepareRecords(array_replace(self::PREVIOUS, $changed));
        $this->manager->expects(self::never())->method('create');
        $this->connection->expects(self::never())->method('update');
        $this->expectException(LocalizedException::class);
        try {
            $this->renewal->schedule(12, self::CHANGES, 7, $this->snapshot());
        } finally {
            self::assertSame('rollback', end($this->events));
        }
    }

    public static function unavailableRows(): iterable
    {
        yield 'revoked' => [['revoked_at' => '2020-01-01 00:00:00']];
        yield 'expired' => [['ends_at' => '2020-01-01 00:00:00']];
        yield 'without an end' => [['ends_at' => null]];
        yield 'externally managed' => [['external_source' => 'erp']];
        yield 'stale reviewed price' => [['price_value' => '18.2500']];
    }

    public function testSkuChangeSinceReviewRejectsRenewal(): void
    {
        $this->prepareRecords(self::PREVIOUS, 'Child-Changed');
        $this->manager->expects(self::never())->method('create');
        $this->connection->expects(self::never())->method('update');
        $this->expectExceptionMessage('exact product SKU has changed');
        $this->renewal->schedule(12, self::CHANGES, 7, $this->snapshot());
    }

    public function testConcurrentSuccessorRejectsASecondRenewal(): void
    {
        $this->prepareRecords(self::PREVIOUS, 'Child-Ü', '13');
        $this->manager->expects(self::never())->method('create');
        $this->connection->expects(self::never())->method('update');
        $this->expectExceptionMessage('already scheduled');
        $this->renewal->schedule(12, self::CHANGES, 7, $this->snapshot());
    }

    public function testManagerOverlapFailureRollsBack(): void
    {
        $this->prepareRecords(self::PREVIOUS);
        $this->manager->expects(self::once())->method('create')->willThrowException(new LocalizedException(__('Overlapping period.')));
        $this->connection->expects(self::never())->method('update');
        $this->expectExceptionMessage('Overlapping period.');
        try {
            $this->renewal->schedule(12, self::CHANGES, 7, $this->snapshot());
        } finally {
            self::assertSame('rollback', end($this->events));
        }
    }

    public function testLinkFailureRollsBackTheNewSuccessor(): void
    {
        $this->prepareRecords(self::PREVIOUS);
        $this->manager->expects(self::once())->method('create')->willReturn(13);
        $this->connection->expects(self::once())->method('update')->willReturn(0);
        $this->expectExceptionMessage('scope could not be verified');
        try {
            $this->renewal->schedule(12, self::CHANGES, 7, $this->snapshot());
        } finally {
            self::assertSame('rollback', end($this->events));
        }
    }

    public function testPreviewRejectsScopeChangesAndEndBeforeStart(): void
    {
        $this->manager->expects(self::exactly(2))->method('search')->willReturn([self::PREVIOUS]);
        $this->connection->expects(self::never())->method('beginTransaction');
        try {
            $this->renewal->preview(12, self::CHANGES + ['starts_at' => '2099-01-02 00:00:00'], $this->snapshot());
            self::fail('A successor cannot change the start time.');
        } catch (LocalizedException $exception) {
            self::assertStringContainsString('scope of a renewal', $exception->getMessage());
        }
        $this->expectExceptionMessage('end time must be later');
        $this->renewal->preview(12, array_replace(self::CHANGES, ['ends_at' => self::PREVIOUS['ends_at']]), $this->snapshot());
    }

    private function snapshot(): string
    {
        return $this->renewal->snapshot(self::PREVIOUS);
    }

    private function prepareRecords(array $row, string $sku = 'Child-Ü', string|false $successor = false): void
    {
        $lookups = [
            ['scope-read', 'p_kramkit_customer_price', false, '17'],
            ['customer-lock', 'p_customer_entity', true, '17'],
            ['product-lock', 'p_catalog_product_entity', true, $sku],
            ['successor-lock', 'p_kramkit_customer_price', true, $successor]
        ];
        $this->connection->method('fetchOne')->willReturnCallback(function (Select $select) use (&$lookups) {
            [$event, $table, $locks, $value] = array_shift($lookups);
            $this->events[] = $event;
            self::assertArrayHasKey($table, $select->getPart(Select::FROM));
            self::assertSame($locks, $select->getPart(Select::FOR_UPDATE));
            return $value;
        });
        $this->connection->method('fetchRow')->willReturnCallback(function (Select $select) use ($row) {
            $this->events[] = 'agreement-lock';
            self::assertTrue($select->getPart(Select::FOR_UPDATE));
            return $row;
        });
    }
}
