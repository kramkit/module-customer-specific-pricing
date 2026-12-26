<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Import;

use KramKit\CustomerSpecificPricing\Model\Import\BatchHistory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BatchHistoryTest extends TestCase
{
    public function testFiltersByWebsiteAfterGroupingSoCountsIncludeEveryMember(): void
    {
        $batchId = '0123456789abcdef0123456789abcdef';
        $select = $this->createMock(Select::class);
        $select->expects(self::once())->method('from')->with(['agreement' => 'pricing_table'], self::arrayHasKey('member_count'))
            ->willReturnSelf();
        $where = [];
        $select->expects(self::exactly(2))->method('where')->willReturnCallback(
            static function (string $condition, mixed $value = null) use ($select, &$where): Select {
                $where[] = [$condition, $value];
                return $select;
            }
        );
        $select->expects(self::once())->method('having')->with('SUM(agreement.website_id = ?) > 0', 2)->willReturnSelf();
        $select->expects(self::once())->method('group')->with('agreement.batch_id')->willReturnSelf();
        $select->expects(self::once())->method('order')->with('latest_agreement_id DESC')->willReturnSelf();
        $select->expects(self::once())->method('limit')->with(26, 25)->willReturnSelf();
        $adapter = $this->createMock(AdapterInterface::class);
        $adapter->method('select')->willReturn($select);
        $summary = [['batch_id' => $batchId, 'website_count' => '2', 'member_count' => '20']];
        $adapter->expects(self::once())->method('fetchAll')->with($select)->willReturn($summary);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getTableName')->willReturn('pricing_table');
        $resource->method('getConnection')->willReturn($adapter);

        self::assertSame($summary, (new BatchHistory($resource))->search('2', $batchId, 2));
        self::assertSame([['agreement.batch_id IS NOT NULL', null], ['agreement.batch_id = ?', $batchId]], $where);
    }

    #[DataProvider('invalidFilters')]
    public function testRejectsInvalidScopeBeforeQuerying(mixed $websiteId, mixed $batchId): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        $this->expectException(LocalizedException::class);
        (new BatchHistory($resource))->search($websiteId, $batchId, 1);
    }

    public static function invalidFilters(): iterable
    {
        yield [['2'], ''];
        yield ['65536', ''];
        yield ['0', ''];
        yield ['', ['abc']];
        yield ['', 'abc'];
    }
}
