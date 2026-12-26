<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Agreement;

use KramKit\CustomerSpecificPricing\Model\Agreement\ExpiryReport;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExpiryReportTest extends TestCase
{
    #[DataProvider('invalidFilters')]
    public function testRejectsInvalidFiltersBeforeDatabaseAccess(mixed $website, mixed $days): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        $this->expectException(LocalizedException::class);
        iterator_to_array((new ExpiryReport($resource))->rows($website, $days));
    }

    public static function invalidFilters(): iterable
    {
        yield [null, 30];
        yield ['0', 30];
        yield ['65536', 30];
        yield ['1 OR 1=1', 30];
        yield ['1', 0];
        yield ['1', '030'];
        yield ['1', '31'];
        yield ['1', 30.0];
    }

    public function testProjectsOnlySafeFieldsAndIncludesRenewalOnlyWhenPresent(): void
    {
        $conditions = [];
        $rows = [
            $this->row(1) + ['price_value' => 'secret', 'reference' => 'secret', 'external_id' => 'secret'],
            array_replace($this->row(2), ['current_successor_id' => '5', 'list_sku' => 'Approved SKU', 'price_list_id' => '9',
                'customer_id' => null, 'list_code' => 'retail', 'list_revision' => '2'])
        ];
        $report = $this->report([$rows], $conditions);
        $result = iterator_to_array($report->rows('1', '30', true));
        self::assertCount(2, $result);
        self::assertArrayNotHasKey('price_value', $result[0]);
        self::assertArrayNotHasKey('reference', $result[0]);
        self::assertArrayNotHasKey('external_id', $result[0]);
        self::assertArrayNotHasKey('current_successor_id', $result[0]);
        self::assertSame(5, $result[1]['current_successor_id']);
        self::assertSame(9, $result[1]['price_list_id']);
        self::assertSame('Approved SKU', $result[1]['sku']);
        self::assertSame(2, $result[1]['list_revision']);
        self::assertContains(['agreement.website_id = ?', 1], $conditions);
        self::assertContains(['agreement.revoked_at IS NULL', null], $conditions);
        self::assertNotContains(['successor.agreement_id IS NULL', null], $conditions);
    }

    public function testPaginatesByEndAndIdAndExcludesRenewedByDefault(): void
    {
        $conditions = [];
        $page = [];
        for ($id = 1; $id <= ExpiryReport::PAGE_SIZE; ++$id) {
            $page[] = $this->row($id);
        }
        $report = $this->report([$page, [$this->row(501)]], $conditions);
        self::assertCount(501, iterator_to_array($report->rows(1, 7)));
        self::assertContains(['successor.agreement_id IS NULL', null], $conditions);
        self::assertContains([
            '(agreement.ends_at > ? OR (agreement.ends_at = ? AND agreement.agreement_id > 500))',
            '2030-01-01 00:00:00'
        ], $conditions);
    }

    public function testRejectsInconsistentPagination(): void
    {
        $conditions = [];
        $report = $this->report([[$this->row(2), $this->row(1)]], $conditions);
        $this->expectException(LocalizedException::class);
        iterator_to_array($report->rows(1));
    }

    private function row(int $id): array
    {
        return [
            'agreement_id' => (string)$id, 'customer_id' => '3', 'sku' => 'SKU-東京',
            'min_qty' => '1.0000', 'ends_at' => '2030-01-01 00:00:00', 'external_source' => null,
            'price_list_id' => null, 'list_code' => null, 'list_revision' => null
        ];
    }

    private function report(array $pages, array &$conditions): ExpiryReport
    {
        $select = $this->createStub(Select::class);
        foreach (['from', 'joinInner', 'joinLeft', 'order', 'limit'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $select->method('where')->willReturnCallback(static function (string $sql, mixed $value = null)
            use (&$conditions, $select) {
            $conditions[] = [$sql, $value];
            return $select;
        });
        $adapter = $this->createStub(AdapterInterface::class);
        $adapter->method('select')->willReturn($select);
        $adapter->method('quote')->willReturnCallback(static fn(string $value): string => "'" . $value . "'");
        $adapter->method('fetchAll')->willReturnOnConsecutiveCalls(...$pages);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($adapter);
        $resource->method('getTableName')->willReturnCallback(static fn(string $name): string => $name);
        return new ExpiryReport($resource);
    }
}
