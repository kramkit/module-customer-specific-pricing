<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Import;

use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use KramKit\CustomerSpecificPricing\Model\Import\CsvReader;
use KramKit\CustomerSpecificPricing\Model\Import\Importer;
use KramKit\CustomerSpecificPricing\Model\Import\ImportException;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImporterTest extends TestCase
{
    #[DataProvider('modes')]
    public function testRunsAllWritesInsideOneOuterTransaction(bool $apply): void
    {
        $level = 0;
        $adapter = $this->connection($level);
        $adapter->expects(self::exactly($apply ? 3 : 2))->method('commit')->willReturnCallback(
            static function () use (&$level, $adapter) { --$level; return $adapter; }
        );
        $adapter->expects(self::exactly($apply ? 0 : 1))->method('rollBack')->willReturnCallback(
            static function () use (&$level, $adapter) { --$level; return $adapter; }
        );
        $batchId = null;
        $adapter->expects(self::exactly($apply ? 2 : 0))->method('update')->willReturnCallback(
            static function (string $table, array $values, array $where) use (&$batchId, &$level): int {
                self::assertSame(1, $level);
                self::assertSame('prefix_kramkit_customer_price', $table);
                self::assertMatchesRegularExpression('/\A[a-f0-9]{32}\z/', $values['batch_id']);
                self::assertSame(2, $values['batch_size']);
                self::assertSame(['agreement_id = ?' => 42, 'batch_id IS NULL', 'revoked_at IS NULL'], $where);
                if ($batchId !== null) {
                    self::assertSame($batchId, $values['batch_id']);
                }
                $batchId = $values['batch_id'];
                return 1;
            }
        );
        $manager = $this->createMock(AgreementManager::class);
        $manager->expects(self::exactly(2))->method('create')->willReturnCallback(
            static function (array $input, int $actor) use ($adapter, &$level): int {
                self::assertSame(1, $level);
                self::assertSame(0, $actor);
                $adapter->beginTransaction();
                self::assertSame(2, $level);
                $adapter->commit();
                return 42;
            }
        );
        $importer = $this->importer($manager, $adapter);
        self::assertSame(2, $importer->import('ignored.csv', $apply));
        self::assertSame($batchId, $importer->getBatchId());
        self::assertSame(0, $level);
    }

    #[DataProvider('modes')]
    public function testBadRowUnwindsMagentoNestedRollbackAndNeverCommits(bool $apply): void
    {
        $level = 0;
        $adapter = $this->connection($level);
        $adapter->expects(self::once())->method('commit')->willReturnCallback(
            static function () use (&$level, $adapter) { --$level; return $adapter; }
        );
        $adapter->expects(self::exactly(2))->method('rollBack')->willReturnCallback(
            static function () use (&$level, $adapter) { --$level; return $adapter; }
        );
        $adapter->expects(self::exactly($apply ? 1 : 0))->method('update')->willReturn(1);
        $called = 0;
        $manager = $this->createMock(AgreementManager::class);
        $manager->expects(self::exactly(2))->method('create')->willReturnCallback(
            static function () use ($adapter, &$called): int {
                $adapter->beginTransaction();
                if (++$called === 2) {
                    $adapter->rollBack();
                    throw new LocalizedException(new Phrase('The agreement overlaps an existing agreement.'));
                }
                $adapter->commit();
                return 42;
            }
        );
        try {
            $importer = $this->importer($manager, $adapter);
            $importer->import('ignored.csv', $apply);
            self::fail('Expected the second row to fail.');
        } catch (ImportException $error) {
            self::assertSame('Row 3: The agreement overlaps an existing agreement.', $error->getMessage());
        }
        self::assertNull($importer->getBatchId());
        self::assertSame(0, $level);
    }

    public function testHidesDatabaseErrorDetailsAndUnwindsLeakedNestedLevel(): void
    {
        $level = 0;
        $adapter = $this->connection($level);
        $adapter->expects(self::never())->method('commit');
        $adapter->expects(self::exactly(2))->method('rollBack')->willReturnCallback(
            static function () use (&$level, $adapter) { --$level; return $adapter; }
        );
        $manager = $this->createMock(AgreementManager::class);
        $manager->expects(self::once())->method('create')->willReturnCallback(static function () use ($adapter): never {
            $adapter->beginTransaction();
            throw new \RuntimeException('private SQL, customer and password');
        });
        try {
            $this->importer($manager, $adapter)->import('ignored.csv', true);
            self::fail('Expected an internal failure.');
        } catch (ImportException $error) {
            self::assertSame('Row 2: the agreement could not be saved. No changes were committed.', $error->getMessage());
        }
        self::assertSame(0, $level);
    }

    public function testRefusesAnExistingTransactionWithoutTouchingIt(): void
    {
        $level = 1;
        $adapter = $this->connection($level);
        $adapter->expects(self::never())->method('beginTransaction');
        $adapter->expects(self::never())->method('rollBack');
        $manager = $this->createMock(AgreementManager::class);
        $manager->expects(self::never())->method('create');
        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('without an active transaction');
        $this->importer($manager, $adapter)->import('ignored.csv', true);
    }

    public function testReportsUnconfirmedRollbackWithoutClaimingSuccess(): void
    {
        $level = 0;
        $adapter = $this->connection($level);
        $adapter->expects(self::never())->method('commit');
        $adapter->expects(self::once())->method('rollBack')->willThrowException(new \RuntimeException('private SQL'));
        $manager = $this->createMock(AgreementManager::class);
        $manager->expects(self::once())->method('create')->willThrowException(
            new LocalizedException(new Phrase('Invalid agreement.'))
        );
        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('Import failed and rollback could not be confirmed. Check database health before retrying.');
        $this->importer($manager, $adapter)->import('ignored.csv', true);
    }

    public function testBatchStampFailureRollsBackTheAppliedImport(): void
    {
        $level = 0;
        $adapter = $this->connection($level);
        $adapter->expects(self::never())->method('commit');
        $adapter->expects(self::once())->method('update')->willReturn(0);
        $adapter->expects(self::once())->method('rollBack')->willReturnCallback(
            static function () use (&$level, $adapter) { --$level; return $adapter; }
        );
        $manager = $this->createMock(AgreementManager::class);
        $manager->expects(self::once())->method('create')->willReturn(42);
        $importer = $this->importer($manager, $adapter);
        try {
            $importer->import('ignored.csv', true);
            self::fail('Expected batch stamping to fail.');
        } catch (ImportException $error) {
            self::assertSame('Row 2: import batch metadata could not be saved.', $error->getMessage());
        }
        self::assertNull($importer->getBatchId());
        self::assertSame(0, $level);
    }

    public static function modes(): iterable
    {
        yield 'validate' => [false];
        yield 'apply' => [true];
    }

    private function connection(int &$level): AdapterInterface
    {
        $adapter = $this->createMock(AdapterInterface::class);
        $adapter->method('getTransactionLevel')->willReturnCallback(static function () use (&$level): int {
            return $level;
        });
        $adapter->method('beginTransaction')->willReturnCallback(
            static function () use (&$level, $adapter) { ++$level; return $adapter; }
        );
        return $adapter;
    }

    private function importer(AgreementManager $manager, AdapterInterface $adapter): Importer
    {
        $reader = $this->createStub(CsvReader::class);
        $reader->method('read')->willReturn([
            ['row' => 2, 'input' => ['sku' => 'FIRST']], ['row' => 3, 'input' => ['sku' => 'SECOND']]
        ]);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($adapter);
        $resource->method('getTableName')->willReturnCallback(static fn (string $name): string => 'prefix_' . $name);
        return new Importer($reader, $manager, $resource);
    }
}
