<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Pricing;

use KramKit\CustomerSpecificPricing\Model\Pricing\AgreementLookup;
use Magento\Customer\Model\Config\Share;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\SelectRenderer;
use Magento\Store\Model\Store;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CheckoutLookupTest extends TestCase
{
    #[DataProvider('sharingScopes')]
    public function testExistenceReadPreservesEveryPricingFilterAndBoundsItsPayload(bool $global): void
    {
        $db = $this->createMock(Mysql::class);
        $renderer = new SelectRenderer([]);
        $db->method('select')->willReturnCallback(static fn (): Select => new Select($db, $renderer));
        $db->method('quoteInto')->willReturnCallback(static function (string $condition, mixed $value): string {
            return str_replace('?', json_encode($value, JSON_THROW_ON_ERROR), $condition);
        });
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnArgument(0);
        $sharing = $this->createStub(Share::class);
        $sharing->method('isGlobalScope')->willReturn($global);
        $store = $this->store(2);
        $lookup = new AgreementLookup($resource, $sharing);
        $pricingBranches = [];
        $db->expects(self::once())->method('fetchAll')->willReturnCallback(
            static function (Select $query) use (&$pricingBranches): array {
                self::assertSame([], $query->getPart(Select::FROM));
                self::assertSame([], $query->getPart(Select::ORDER));
                $pricingBranches = array_column($query->getPart(Select::UNION), 0);
                return [];
            }
        );
        $db->expects(self::once())->method('fetchOne')->willReturnCallback(
            static function (Select $query) use (&$pricingBranches, $global): string {
                self::assertSame(1, $query->getPart(Select::LIMIT_COUNT));
                self::assertSame([], $query->getPart(Select::ORDER));
                self::assertSame([], $query->getPart(Select::FROM));
                $branches = $query->getPart(Select::UNION);
                self::assertCount(2, $branches);
                foreach ($branches as $index => [$wrapper, $type]) {
                    self::assertSame(Select::SQL_UNION_ALL, $type);
                    $source = $wrapper->getPart(Select::FROM)['candidate']['tableName'];
                    self::assertSame($pricingBranches[$index]->getPart(Select::FROM), $source->getPart(Select::FROM));
                    self::assertSame($pricingBranches[$index]->getPart(Select::WHERE), $source->getPart(Select::WHERE));
                    self::assertSame(1, $source->getPart(Select::LIMIT_COUNT));
                    self::assertSame([], $source->getPart(Select::ORDER));
                    $columns = $source->getPart(Select::COLUMNS);
                    self::assertCount(1, $columns);
                    self::assertSame('1', (string)$columns[0][1]);
                    self::assertSame('present', $columns[0][2]);
                    self::assertSame(!$global, isset($source->getPart(Select::FROM)['buyer']));
                }
                return '1';
            }
        );
        $lookup->active($store, 12, [23, 23, 24], 1800000000);
        self::assertTrue($lookup->hasActive($store, 12, [23, 23, 24], 1800000000));
    }

    public function testOnlyCompetingRowsAreSortedAndTiesRetainTheSameWinningContract(): void
    {
        $db = $this->createMock(Mysql::class);
        $renderer = new SelectRenderer([]);
        $db->method('select')->willReturnCallback(static fn (): Select => new Select($db, $renderer));
        $db->method('quoteInto')->willReturnArgument(0);
        $rows = [];
        foreach ([
            [12, 2, '1.0000', 0],
            [14, 3, '1.0000', 1],
            [12, 1, '10.0000', 1],
            [12, 44, '10.0000', 0],
            [12, 7, '10.0000', 0],
            [12, 9, '9.9999', 0],
            [12, 11, '10.0001', 1],
        ] as [$product, $id, $threshold, $shared]) {
            $rows[] = [
                'product_id' => (string)$product,
                'agreement_id' => (string)$id,
                'min_qty' => $threshold,
                'shared_source' => (string)$shared,
                'price_type' => 'fixed',
                'price_value' => '9.00',
            ];
        }
        $db->expects(self::once())->method('fetchAll')->willReturn($rows);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnArgument(0);
        $lookup = new AgreementLookup($resource, $this->createStub(Share::class));
        $prices = $lookup->active($this->store(2), 12, [12, 14]);
        self::assertSame(['11', '7', '44', '1', '9', '2'], array_column($prices[12], 'agreement_id'));
        self::assertSame([$rows[1]], $prices[14]);
        $calculator = new \KramKit\CustomerSpecificPricing\Model\Pricing\Calculator();
        self::assertSame(7, $calculator->winner(20, 20, 10, $prices[12])->agreementId);
        self::assertSame(11, $calculator->winner(20, 20, 10.0001, $prices[12])->agreementId);
    }

    public static function sharingScopes(): array
    {
        return [[true], [false]];
    }

    #[DataProvider('invalidScopes')]
    public function testInvalidScopeDoesNotOpenADatabaseConnection(int $website, int $buyer, array $products): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        $lookup = new AgreementLookup($resource, $this->createStub(Share::class));
        self::assertFalse($lookup->hasActive($this->store($website), $buyer, $products));
    }

    public static function invalidScopes(): array
    {
        return [[2, 0, [23]], [0, 12, [23]], [2, 12, []]];
    }

    public function testEveryBuyerAndRepeatedProbeReadsCurrentCoverage(): void
    {
        $db = $this->createMock(Mysql::class);
        $renderer = new SelectRenderer([]);
        $db->method('select')->willReturnCallback(static fn (): Select => new Select($db, $renderer));
        $db->method('quoteInto')->willReturnCallback(
            static fn (string $sql, mixed $value): string => str_replace('?', json_encode($value, JSON_THROW_ON_ERROR), $sql)
        );
        $db->expects(self::exactly(3))->method('fetchOne')->willReturnOnConsecutiveCalls('1', false, false);
        $db->expects(self::never())->method('fetchAll');
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnArgument(0);
        $sharing = $this->createStub(Share::class);
        $sharing->method('isGlobalScope')->willReturn(true);
        $lookup = new AgreementLookup($resource, $sharing);
        $store = $this->store(2);
        self::assertTrue($lookup->hasActive($store, 12, [23]));
        self::assertFalse($lookup->hasActive($store, 13, [23]));
        self::assertFalse($lookup->hasActive($store, 12, [23]));
    }

    private function store(int $website): Store
    {
        $store = $this->createStub(Store::class);
        $store->method('getWebsiteId')->willReturn($website);
        $store->method('getBaseCurrencyCode')->willReturn('CAD');
        return $store;
    }
}
