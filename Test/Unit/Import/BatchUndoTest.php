<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Import;

use KramKit\CustomerSpecificPricing\Model\Import\BatchUndo;
use KramKit\CustomerSpecificPricing\Model\Import\ImportException;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BatchUndoTest extends TestCase
{
    private const BATCH = '0123456789abcdef0123456789abcdef';

    public function testPreviewIsReadOnlyAndReportsCompleteBatchCount(): void
    {
        $level = 0;
        [$undo, $adapter, $select] = $this->service($this->members(), $level);
        $select->expects(self::never())->method('forUpdate');
        $adapter->expects(self::never())->method('beginTransaction');
        $adapter->expects(self::never())->method('commit');
        $adapter->expects(self::never())->method('rollBack');
        $adapter->expects(self::never())->method('update');
        self::assertSame(2, $undo->undo(self::BATCH));
    }

    public function testApplyLocksAllMembersAndRevokesAtomicallyWithCliActor(): void
    {
        $level = 0;
        [$undo, $adapter, $select] = $this->service($this->members(), $level);
        $select->expects(self::once())->method('forUpdate')->willReturnSelf();
        $adapter->expects(self::once())->method('beginTransaction')->willReturnCallback(
            static function () use (&$level, $adapter) { ++$level; return $adapter; }
        );
        $adapter->expects(self::once())->method('update')->willReturnCallback(
            static function (string $table, array $values, array $where) use (&$level): int {
                self::assertSame(1, $level);
                self::assertSame('prefix_kramkit_customer_price', $table);
                self::assertSame(0, $values['revoked_by']);
                self::assertMatchesRegularExpression('/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/', $values['revoked_at']);
                self::assertSame(['batch_id = ?' => self::BATCH, 'revoked_at IS NULL'], $where);
                return 2;
            }
        );
        $adapter->expects(self::once())->method('commit')->willReturnCallback(
            static function () use (&$level, $adapter) { --$level; return $adapter; }
        );
        $adapter->expects(self::never())->method('rollBack');
        self::assertSame(2, $undo->undo(self::BATCH, true));
        self::assertSame(0, $level);
    }

    #[DataProvider('invalidBatches')]
    public function testRejectsMissingChangedOrIncompleteBatches(array $rows, bool $apply, string $reason): void
    {
        $level = 0;
        [$undo, $adapter, $select] = $this->service($rows, $level);
        $select->expects(self::exactly($apply ? 1 : 0))->method('forUpdate')->willReturnSelf();
        $adapter->expects(self::exactly($apply ? 1 : 0))->method('beginTransaction')->willReturnCallback(
            static function () use (&$level, $adapter) { ++$level; return $adapter; }
        );
        $adapter->expects(self::exactly($apply ? 1 : 0))->method('rollBack')->willReturnCallback(
            static function () use (&$level, $adapter) { --$level; return $adapter; }
        );
        $adapter->expects(self::never())->method('update');
        $adapter->expects(self::never())->method('commit');
        try {
            $undo->undo(self::BATCH, $apply);
            self::fail('Expected an ineligible batch to be rejected.');
        } catch (ImportException $error) {
            self::assertStringContainsString($reason, $error->getMessage());
        }
        self::assertSame(0, $level);
    }

    public static function invalidBatches(): iterable
    {
        $valid = ['agreement_id' => 1, 'batch_size' => 1, 'revoked_at' => null];
        foreach ([false, true] as $apply) {
            yield 'missing ' . (int)$apply => [[], $apply, 'does not exist'];
            yield 'revoked or replaced ' . (int)$apply => [[array_replace($valid, ['revoked_at' => '2027-01-01 00:00:00'])], $apply, 'revoked or replaced'];
            yield 'missing member ' . (int)$apply => [[array_replace($valid, ['batch_size' => 2])], $apply, 'incomplete'];
            yield 'missing size ' . (int)$apply => [[array_replace($valid, ['batch_size' => null])], $apply, 'inconsistent'];
            yield 'oversized ' . (int)$apply => [[array_replace($valid, ['batch_size' => 10001])], $apply, 'inconsistent'];
            yield 'inconsistent size ' . (int)$apply => [[array_replace($valid, ['batch_size' => 2]), $valid], $apply, 'inconsistent'];
        }
    }

    public function testConcurrentChangeRollsBackRatherThanPartlyRevoking(): void
    {
        $level = 0;
        [$undo, $adapter, $select] = $this->service($this->members(), $level);
        $select->expects(self::once())->method('forUpdate')->willReturnSelf();
        $adapter->expects(self::once())->method('beginTransaction')->willReturnCallback(
            static function () use (&$level, $adapter) { ++$level; return $adapter; }
        );
        $adapter->expects(self::once())->method('update')->willReturn(1);
        $adapter->expects(self::never())->method('commit');
        $adapter->expects(self::once())->method('rollBack')->willReturnCallback(
            static function () use (&$level, $adapter) { --$level; return $adapter; }
        );
        try {
            $undo->undo(self::BATCH, true);
            self::fail('Expected a changed batch to fail.');
        } catch (ImportException $error) {
            self::assertSame('The batch changed during undo. No changes were committed.', $error->getMessage());
        }
        self::assertSame(0, $level);
    }

    #[DataProvider('invalidIds')]
    public function testRejectsInvalidBatchIdsBeforeAccessingTheDatabase(string $id): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('32 lowercase hexadecimal');
        (new BatchUndo($resource))->undo($id, true);
    }

    public static function invalidIds(): iterable
    {
        yield [''];
        yield [str_repeat('A', 32)];
        yield [str_repeat('a', 31)];
        yield [str_repeat('a', 33)];
        yield [str_repeat('g', 32)];
    }

    public function testRefusesAForeignTransactionWithoutChangingIt(): void
    {
        $adapter = $this->createMock(AdapterInterface::class);
        $adapter->expects(self::once())->method('getTransactionLevel')->willReturn(1);
        $adapter->expects(self::never())->method('beginTransaction');
        $adapter->expects(self::never())->method('rollBack');
        $adapter->expects(self::never())->method('update');
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($adapter);
        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('without an active transaction');
        (new BatchUndo($resource))->undo(self::BATCH, true);
    }

    private function members(): array
    {
        return [
            ['agreement_id' => 1, 'batch_size' => '2', 'revoked_at' => null],
            ['agreement_id' => 2, 'batch_size' => '2', 'revoked_at' => null]
        ];
    }

    private function service(array $rows, int &$level): array
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->expects(self::once())->method('where')->with('batch_id = ?', self::BATCH)->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $select->method('limit')->willReturnSelf();
        $adapter = $this->createMock(AdapterInterface::class);
        $adapter->expects(self::once())->method('select')->willReturn($select);
        $adapter->expects(self::once())->method('fetchAll')->with($select)->willReturn($rows);
        $adapter->method('getTransactionLevel')->willReturnCallback(static function () use (&$level): int { return $level; });
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($adapter);
        $resource->method('getTableName')->willReturnCallback(static fn (string $name): string => 'prefix_' . $name);
        return [new BatchUndo($resource), $adapter, $select];
    }
}
