<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Agreement;

use KramKit\CustomerSpecificPricing\Model\Agreement\InputValidator;
use KramKit\CustomerSpecificPricing\Model\Agreement\Replacement;
use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\SelectRenderer;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ReplacementTest extends TestCase
{
    private const PREVIOUS = [
        'agreement_id' => '12', 'website_id' => '2', 'customer_id' => '17', 'product_id' => '9',
        'sku' => 'Child-Ü', 'currency_code' => 'EUR', 'min_qty' => '1.2500', 'price_type' => 'fixed',
        'price_value' => '18.0000', 'starts_at' => '2020-01-01 12:00:00', 'ends_at' => '2099-01-01 12:00:00',
        'reference' => 'Contract-Ü', 'revoked_at' => null
    ];

    private Mysql $connection;
    private AgreementManager $manager;
    private Replacement $replacement;
    private int $transactionLevel = 0;
    private array $events = [];

    protected function setUp(): void
    {
        $this->connection = $this->createPartialMock(Mysql::class, [
            'select', 'quote', 'fetchRow', 'fetchOne', 'getTransactionLevel', 'beginTransaction',
            'commit', 'rollBack', 'update'
        ]);
        $this->connection->method('select')->willReturnCallback(fn () => new Select($this->connection, new SelectRenderer([])));
        $this->connection->method('quote')->willReturnCallback(static fn ($value) => "'" . $value . "'");
        $this->connection->method('getTransactionLevel')->willReturnCallback(fn () => $this->transactionLevel);
        $this->connection->method('beginTransaction')->willReturnCallback(function () {
            $this->events[] = 'begin';
            ++$this->transactionLevel;
            return $this->connection;
        });
        $this->connection->method('commit')->willReturnCallback(function () {
            $this->events[] = 'commit';
            --$this->transactionLevel;
            return $this->connection;
        });
        $this->connection->method('rollBack')->willReturnCallback(function () {
            $this->events[] = 'rollback';
            --$this->transactionLevel;
            return $this->connection;
        });
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnCallback(static fn ($name) => 'p_' . $name);
        $this->manager = $this->createMock(AgreementManager::class);
        $this->replacement = new Replacement($resource, $this->manager, new InputValidator());
    }

    public function testAtomicSwapPreservesScopeDatesReferenceAndLinksPredecessor(): void
    {
        $this->prepareRecords(self::PREVIOUS);
        $this->connection->expects(self::exactly(3))->method('update')->willReturnCallback(function ($table, $values, $where) {
            self::assertSame('p_kramkit_customer_price', $table);
            if (isset($values['revoked_at'])) {
                $this->events[] = 'revoke';
                self::assertSame(7, $values['revoked_by']);
                self::assertSame(['agreement_id = ?' => 12, 'revoked_at IS NULL'], $where);
            } elseif (isset($values['renews_id'])) {
                self::assertSame(['renews_id' => 13], $values);
                self::assertSame(['renews_id = ?' => 12, 'revoked_at IS NULL'], $where);
            } else {
                $this->events[] = 'link';
                self::assertSame(['replaces_id' => 12], $values);
                self::assertSame(13, $where['agreement_id = ?']);
                self::assertSame(9, $where['product_id = ?']);
                self::assertSame(17, $where['customer_id = ?']);
                self::assertSame(2, $where['website_id = ?']);
                self::assertSame('EUR', $where['currency_code = ?']);
                self::assertSame('1.2500', $where['min_qty = ?']);
            }
            return 1;
        });
        $this->manager->expects(self::once())->method('create')->willReturnCallback(function (array $input, int $actorId): int {
            self::assertSame(1, $this->transactionLevel);
            self::assertSame(7, $actorId);
            self::assertSame([
                'website_id' => '2', 'customer_id' => '17', 'sku' => 'Child-Ü', 'currency_code' => 'EUR',
                'min_qty' => '1.2500', 'starts_at' => '2020-01-01 12:00:00', 'ends_at' => '2099-01-01 12:00:00',
                'reference' => 'Contract-Ü', 'price_type' => 'percent', 'price_value' => '15'
            ], $input);
            $this->events[] = 'create';
            return 13;
        });
        self::assertSame(13, $this->replace());
        self::assertSame(['begin', 'revoke', 'create', 'link', 'commit'], $this->events);
        self::assertSame(0, $this->transactionLevel);
    }

    #[DataProvider('unavailableRecords')]
    public function testUnavailablePredecessorNeverWrites(array|false $previous): void
    {
        $this->prepareRecords($previous);
        $this->connection->expects(self::never())->method('update');
        $this->manager->expects(self::never())->method('create');
        try {
            $this->replace();
            self::fail('An unavailable predecessor must fail.');
        } catch (LocalizedException) {
            self::assertSame(['begin', 'rollback'], $this->events);
        }
    }

    public static function unavailableRecords(): iterable
    {
        yield 'missing' => [false];
        yield 'revoked' => [array_replace(self::PREVIOUS, ['revoked_at' => '2026-01-01 00:00:00'])];
        yield 'externally managed' => [self::PREVIOUS + ['external_source' => 'atlas']];
        yield 'expired' => [array_replace(self::PREVIOUS, ['ends_at' => '2000-01-01 00:00:00'])];
    }

    public function testExactSkuChangeSinceReviewRollsBackBeforeRevocation(): void
    {
        $this->prepareRecords(self::PREVIOUS, 'Reassigned-SKU');
        $this->connection->expects(self::never())->method('update');
        $this->manager->expects(self::never())->method('create');
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('exact product SKU has changed');
        try {
            $this->replace();
        } finally {
            self::assertSame(['begin', 'rollback'], $this->events);
        }
    }

    public function testStaleReviewedScopeFailsBeforeRevocation(): void
    {
        $this->prepareRecords(array_replace(self::PREVIOUS, ['customer_id' => '19']));
        $this->connection->expects(self::never())->method('update');
        $this->manager->expects(self::never())->method('create');
        $this->expectException(LocalizedException::class);
        try {
            $this->replace();
        } finally {
            self::assertSame(['begin', 'rollback'], $this->events);
        }
    }

    public function testConditionalRevokeMustAffectOneRow(): void
    {
        $this->prepareRecords(self::PREVIOUS);
        $this->connection->expects(self::once())->method('update')->willReturn(0);
        $this->manager->expects(self::never())->method('create');
        $this->expectException(LocalizedException::class);
        try {
            $this->replace();
        } finally {
            self::assertSame(['begin', 'rollback'], $this->events);
        }
    }

    public function testManagerValidationFailureRollsBackRevocation(): void
    {
        $this->prepareRecords(self::PREVIOUS);
        $this->connection->expects(self::once())->method('update')->willReturn(1);
        $this->manager->expects(self::once())->method('create')->willThrowException(new LocalizedException(__('Invalid price.')));
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Invalid price.');
        try {
            $this->replace();
        } finally {
            self::assertSame(['begin', 'rollback'], $this->events);
        }
    }

    public function testNewProductScopeMismatchRollsBackBothRows(): void
    {
        $this->prepareRecords(self::PREVIOUS);
        $this->connection->expects(self::exactly(2))->method('update')->willReturnOnConsecutiveCalls(1, 0);
        $this->manager->expects(self::once())->method('create')->willReturn(13);
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('scope could not be verified');
        try {
            $this->replace();
        } finally {
            self::assertSame(['begin', 'rollback'], $this->events);
        }
    }

    public function testOnlyAuthenticatedAdminCanReplace(): void
    {
        $this->connection->expects(self::never())->method('beginTransaction');
        $this->manager->expects(self::never())->method('create');
        $this->expectException(LocalizedException::class);
        $this->replacement->replace(12, ['price_type' => 'fixed', 'price_value' => '10'], 0, $this->replacement->snapshot(self::PREVIOUS));
    }

    public function testScopeFieldsCannotBePassedAsChanges(): void
    {
        $this->connection->expects(self::never())->method('beginTransaction');
        $this->manager->expects(self::never())->method('create');
        $this->expectException(LocalizedException::class);
        $this->replacement->replace(12, ['customer_id' => 19, 'price_value' => '10'], 7, $this->replacement->snapshot(self::PREVIOUS));
    }

    public function testAnExistingTransactionCannotBeCommittedByReplacement(): void
    {
        $this->transactionLevel = 1;
        $this->connection->expects(self::never())->method('beginTransaction');
        $this->manager->expects(self::never())->method('create');
        $this->expectException(LocalizedException::class);
        $this->replace();
    }

    private function replace(): int
    {
        return $this->replacement->replace(12, ['price_type' => 'percent', 'price_value' => '15'], 7, $this->replacement->snapshot(self::PREVIOUS));
    }

    private function prepareRecords(array|false $previous, string $sku = 'Child-Ü'): void
    {
        $this->connection->method('fetchRow')->willReturn($previous);
        $this->connection->method('fetchOne')->willReturnOnConsecutiveCalls('17', $sku);
    }
}
