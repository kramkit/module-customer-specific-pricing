<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Agreement;

use KramKit\CustomerSpecificPricing\Model\Agreement\ExpirationQueue;
use KramKit\CustomerSpecificPricing\Model\Agreement\ExpiryReport;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExpirationQueueTest extends TestCase
{
    #[DataProvider('invalidParameters')]
    public function testRejectsInvalidParametersBeforeQuerying(int $website, int $window, string $type, int $page, bool $shared): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        $report = $this->createMock(ExpiryReport::class);
        $report->expects(self::never())->method('query');

        $this->expectException(LocalizedException::class);
        (new ExpirationQueue($resource, $report))->page($website, $window, $type, $page, $shared);
    }

    public static function invalidParameters(): iterable
    {
        yield 'administrator website' => [0, 7, 'all', 1, true];
        yield 'out of range website' => [65536, 7, 'all', 1, true];
        yield 'unsupported window' => [1, 31, 'all', 1, true];
        yield 'unknown type' => [1, 7, 'unknown', 1, true];
        yield 'nonpositive page' => [1, 7, 'all', 0, true];
        yield 'shared without permission' => [1, 7, 'shared', 1, false];
    }

    public function testSummaryUsesOneUtcWindowAndMasksSharedCounts(): void
    {
        $select = $this->createMock(Select::class);
        $select->expects(self::once())->method('reset')->with(Select::COLUMNS)->willReturnSelf();
        $select->expects(self::once())->method('where')->with('agreement.price_list_id IS NULL')->willReturnSelf();
        $select->expects(self::once())->method('columns')->with(self::callback(static function (array $columns): bool {
            self::assertSame('MIN(agreement.ends_at)', (string) $columns['earliest']);
            self::assertSame([
                'manual' => 'SUM(CASE WHEN agreement.price_list_id IS NULL AND agreement.external_source IS NULL THEN 1 ELSE 0 END)',
                'external' => 'SUM(CASE WHEN agreement.price_list_id IS NULL AND agreement.external_source IS NOT NULL THEN 1 ELSE 0 END)',
                'shared' => 'SUM(CASE WHEN agreement.price_list_id IS NOT NULL THEN 1 ELSE 0 END)'
            ], array_map(strval(...), array_intersect_key($columns, array_flip(['manual', 'external', 'shared']))));
            return true;
        }))->willReturnSelf();
        $report = $this->createMock(ExpiryReport::class);
        $report->expects(self::once())->method('query')->with(9, '2026-12-31 23:30:00', '2027-01-07 23:30:00')
            ->willReturn($select);
        $adapter = $this->createMock(AdapterInterface::class);
        $adapter->expects(self::once())->method('fetchRow')->with($select)->willReturn([
            'manual' => '4', 'external' => '3', 'shared' => '500', 'earliest' => '2027-01-01 06:00:00'
        ]);
        $adapter->expects(self::never())->method('fetchAll');

        self::assertSame([
            'counts' => ['manual' => 4, 'external' => 3, 'shared' => 0, 'total' => 7],
            'as_of' => '2026-12-31 23:30:00', 'cutoff' => '2027-01-07 23:30:00', 'earliest' => '2027-01-01 06:00:00'
        ], (new ExpirationQueue($this->resource($adapter), $report))->summary(9, 7, false, 1798759800));
    }

    #[DataProvider('pageTypes')]
    public function testPageReusesSummaryWindowAndUsesSelectedTypeForPaging(
        string $type,
        bool $includeShared,
        array $where,
        int $pages
    ): void {
        $countQuery = $this->createStub(Select::class);
        foreach (['reset', 'columns', 'where'] as $method) {
            $countQuery->method($method)->willReturnSelf();
        }

        $conditions = [];
        $ordering = [];
        $listQuery = $this->createMock(Select::class);
        $listQuery->expects(self::once())->method('limitPage')->with($pages, 25)->willReturnSelf();
        $listQuery->method('where')->willReturnCallback(static function (string $condition) use (&$conditions, $listQuery): Select {
            $conditions[] = $condition;
            return $listQuery;
        });
        $listQuery->method('order')->willReturnCallback(static function (string $sort) use (&$ordering, $listQuery): Select {
            $ordering[] = $sort;
            return $listQuery;
        });

        $queries = [];
        $report = $this->createMock(ExpiryReport::class);
        $report->expects(self::exactly(2))->method('query')->willReturnCallback(static function (
            int $website,
            string $asOf,
            string $cutoff,
            bool $includeRenewed = false
        ) use (&$queries, $countQuery, $listQuery): Select {
            $queries[] = [$website, $asOf, $cutoff, $includeRenewed];
            return count($queries) === 1 ? $countQuery : $listQuery;
        });
        $row = ['agreement_id' => 5, 'reference' => 'Sensitive reference'];
        $projected = ['agreement_id' => 5];
        $report->expects(self::once())->method('project')->with($row)->willReturn($projected);
        $adapter = $this->createMock(AdapterInterface::class);
        $adapter->expects(self::once())->method('fetchRow')->with($countQuery)->willReturn([
            'manual' => '51', 'external' => '26', 'shared' => '24', 'earliest' => '2099-01-01 06:00:00'
        ]);
        $adapter->expects(self::once())->method('fetchAll')->with($listQuery)->willReturn([$row]);

        $result = (new ExpirationQueue($this->resource($adapter), $report))->page(11, 90, $type, 99, $includeShared);

        self::assertSame([11, $result['as_of'], $result['cutoff'], false], $queries[0]);
        self::assertSame($queries[0], $queries[1]);
        self::assertSame(['agreement.ends_at ASC', 'agreement.agreement_id ASC'], $ordering);
        self::assertSame($where, $conditions);
        self::assertSame($pages, $result['page']);
        self::assertSame($pages, $result['pages']);
        self::assertSame(['manual' => 51, 'external' => 26, 'shared' => $includeShared ? 24 : 0, 'total' => $includeShared ? 101 : 77], $result['counts']);
        self::assertSame([$projected], $result['rows']);
    }

    public static function pageTypes(): iterable
    {
        yield 'all authorized types' => ['all', true, [], 5];
        yield 'all without shared access' => ['all', false, ['agreement.price_list_id IS NULL'], 4];
        yield 'manual' => ['manual', true, ['agreement.price_list_id IS NULL AND agreement.external_source IS NULL'], 3];
        yield 'external' => ['external', true, ['agreement.price_list_id IS NULL AND agreement.external_source IS NOT NULL'], 2];
        yield 'shared' => ['shared', true, ['agreement.price_list_id IS NOT NULL'], 1];
    }

    private function resource(AdapterInterface $adapter): ResourceConnection
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($adapter);
        return $resource;
    }
}
