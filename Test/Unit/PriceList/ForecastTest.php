<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\PriceList;

use KramKit\CustomerSpecificPricing\Model\Agreement\InputValidator;
use KramKit\CustomerSpecificPricing\Model\Config;
use KramKit\CustomerSpecificPricing\Model\PriceList\Demand;
use KramKit\CustomerSpecificPricing\Model\PriceList\Forecast;
use KramKit\CustomerSpecificPricing\Model\PriceList\Impact;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ForecastTest extends TestCase
{
    private const CONTEXT = ['draft' => ['currency_code' => 'CAD'], 'store_id' => 12, 'at' => 1798759800];

    public function testSampleForecastUsesExactPurchaseQuantitiesAndWeightsEachSideBeforeComparing(): void
    {
        $demand = new Demand($this->createStub(ResourceConnection::class), new InputValidator());
        $impact = $this->createMock(Impact::class);
        $impact->expects(self::once())->method('prepare')->with(20, 'pending-snapshot', 12)->willReturn(self::CONTEXT);
        $impact->expects(self::once())->method('prepareDemand')->with(self::CONTEXT, self::countOf(3))->willReturnArgument(0);
        $impact->expects(self::once())->method('assertCurrent')->with(self::CONTEXT);
        $inputs = [];
        $impact->expects(self::exactly(3))->method('evaluate')->willReturnCallback(static function (
            array $context,
            int $customerId,
            string $sku,
            string $qty
        ) use (&$inputs): array {
            self::assertSame(self::CONTEXT, $context);
            $inputs[] = [$customerId, $sku, $qty];
            return match (count($inputs)) {
                1 => self::prices(2.0001, 3.2002, 'other', 'this_list'),
                2 => self::prices(8.0001, 7.1234),
                3 => self::prices(0.1234, 0.1234, 'native', 'native')
            };
        });
        $config = $this->createMock(Config::class);
        $config->expects(self::once())->method('isEnabled')->with(12)->willReturn(true);

        $csv = "customer_id,sku,qty,occurrences\n17, SKU-É ,1.25,3\n17, sku-É ,0.3333,2\n19,SKU-東京,2.0001,4";
        $result = (new Forecast($impact, $demand, $config))->run(20, 'pending-snapshot', 12, 'sample', 30, $csv);

        self::assertSame([[17, ' SKU-É ', '1.2500'], [17, ' sku-É ', '0.3333'], [19, 'SKU-東京', '2.0001']], $inputs);
        self::assertSame([
            'before' => '13.8205', 'after' => '17.7365', 'difference' => '3.9160',
            'increases' => 1, 'decreases' => 1, 'unchanged' => 1, 'customers' => 2,
            'units' => '12.4170', 'occurrences' => 9,
            'increase_amount' => '4.5004', 'decrease_amount' => '-0.5844',
            'customers_higher' => 1, 'customers_lower' => 0, 'customers_unchanged' => 1
        ], $result['summary']);
        self::assertSame(['4.5004', '-0.5844', '0.0000'], array_column($result['rows'], 'difference'));
        self::assertSame(['2.0001', '8.0001', '0.1234'], array_column($result['rows'], 'before'));
        self::assertSame(['3.2002', '7.1234', '0.1234'], array_column($result['rows'], 'after'));
        self::assertSame(['other', 'this_list', 'native'], array_column($result['rows'], 'before_source'));
        self::assertSame(['this_list', 'this_list', 'native'], array_column($result['rows'], 'after_source'));
        self::assertSame('CAD', $result['currency']);
        self::assertTrue($result['enabled']);
        self::assertSame('2026-12-31 23:30:00', $result['evaluated_at']);
        self::assertFalse($result['truncated']);
        self::assertSame('sample', $result['mode']);
    }

    public function testOpposingChangesCancelForBuyerAfterEachRowIsRounded(): void
    {
        $demand = new Demand($this->createStub(ResourceConnection::class), new InputValidator());
        $impact = $this->preparedImpact();
        $impact->expects(self::exactly(4))->method('evaluate')->willReturnCallback(
            static fn (array $context, int $customerId, string $sku): array => match ($sku) {
                'SKU-UP' => self::prices(1.0000, 1.0001),
                'SKU-DOWN' => self::prices(1.0001, 1.0000),
                'SKU-UP-LARGE' => self::prices(3.0000, 4.0000),
                'SKU-DOWN-LARGE' => self::prices(4.0000, 3.0000)
            }
        );
        $csv = "customer_id,sku,qty,occurrences\n17,SKU-UP,0.5,1\n17,SKU-DOWN,1,1\n"
            . "18,SKU-UP-LARGE,2,2\n19,SKU-DOWN-LARGE,5,7";
        $result = (new Forecast($impact, $demand, $this->createStub(Config::class)))
            ->run(20, 'pending-snapshot', 12, 'sample', 30, $csv);

        self::assertSame(['0.0001', '-0.0001', '4.0000', '-35.0000'], array_column($result['rows'], 'difference'));
        $summary = $result['summary'];
        self::assertSame('4.0001', $summary['increase_amount']);
        self::assertSame('-35.0001', $summary['decrease_amount']);
        self::assertSame('-31.0000', $summary['difference']);
        self::assertSame(3, $summary['customers']);
        self::assertSame(1, $summary['customers_higher']);
        self::assertSame(1, $summary['customers_lower']);
        self::assertSame(1, $summary['customers_unchanged']);
    }

    public function testEmptyHistoryReturnsZeroTotalsAndStillChecksCurrentRevision(): void
    {
        $impact = $this->preparedImpact();
        $impact->expects(self::never())->method('evaluate');
        $impact->expects(self::once())->method('assertCurrent')->with(self::CONTEXT);
        $demand = $this->createMock(Demand::class);
        $demand->expects(self::never())->method('sample');
        $demand->expects(self::once())->method('history')->with(self::CONTEXT, 90)->willReturn(['rows' => [], 'truncated' => false]);
        $config = $this->createStub(Config::class);
        $config->method('isEnabled')->willReturn(false);

        $result = (new Forecast($impact, $demand, $config))->run(20, 'pending-snapshot', 12, 'history', 90, '');

        self::assertSame([
            'before' => '0.0000', 'after' => '0.0000', 'difference' => '0.0000',
            'increases' => 0, 'decreases' => 0, 'unchanged' => 0, 'customers' => 0,
            'units' => '0.0000', 'occurrences' => 0,
            'increase_amount' => '0.0000', 'decrease_amount' => '0.0000',
            'customers_higher' => 0, 'customers_lower' => 0, 'customers_unchanged' => 0
        ], $result['summary']);
        self::assertSame([], $result['rows']);
        self::assertSame('history', $result['mode']);
        self::assertSame(90, $result['days']);
        self::assertFalse($result['enabled']);
        self::assertFalse($result['truncated']);
    }

    public function testTruncatedHistoryReportsOnlyFetchedDemandAndPreservesFlag(): void
    {
        $impact = $this->preparedImpact();
        $impact->expects(self::once())->method('evaluate')->with(self::CONTEXT, 17, 'SKU-01', '2.0000')
            ->willReturn(self::prices(3.5, 3.25));
        $demand = $this->createMock(Demand::class);
        $demand->expects(self::once())->method('history')->with(self::CONTEXT, 7)->willReturn([
            'rows' => [['customer_id' => 17, 'sku' => 'SKU-01', 'qty' => '2.0000', 'occurrences' => 100]],
            'truncated' => true
        ]);

        $result = (new Forecast($impact, $demand, $this->createStub(Config::class)))
            ->run(20, 'pending-snapshot', 12, 'history', 7, '');

        self::assertTrue($result['truncated']);
        self::assertSame('200.0000', $result['summary']['units']);
        self::assertSame('-50.0000', $result['summary']['difference']);
        self::assertSame('0.0000', $result['summary']['increase_amount']);
        self::assertSame('-50.0000', $result['summary']['decrease_amount']);
        self::assertSame(1, $result['summary']['customers_lower']);
        self::assertSame(100, $result['summary']['occurrences']);
    }

    #[DataProvider('invalidModes')]
    public function testInvalidModeOrWindowFailsBeforeLoadingRevisions(string $mode, int $days, string $csv): void
    {
        $impact = $this->createMock(Impact::class);
        $impact->expects(self::never())->method('prepare');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Choose sample demand or a supported order history window.');
        (new Forecast($impact, $this->createStub(Demand::class), $this->createStub(Config::class)))
            ->run(20, 'pending-snapshot', 12, $mode, $days, $csv);
    }

    public static function invalidModes(): iterable
    {
        yield 'unknown mode' => ['Sample', 30, ''];
        yield 'unsupported window' => ['history', 14, ''];
        yield 'negative window' => ['sample', -7, ''];
        yield 'ambiguous input' => ['history', 30, 'customer_id,sku,qty,occurrences'];
    }

    #[DataProvider('invalidLines')]
    public function testInvalidInputLineAbortsWithoutReturningPartialResults(string $mode, string $error): void
    {
        $demand = $this->createStub(Demand::class);
        $demand->method($mode)->willReturn([
            'rows' => array_map(static fn (int $id): array => [
                'customer_id' => $id, 'sku' => 'SKU-01', 'qty' => '1.0000', 'occurrences' => 1
            ], [17, 18, 19]),
            'truncated' => false
        ]);
        $impact = $this->preparedImpact();
        $impact->expects(self::never())->method('assertCurrent');
        $impact->expects(self::exactly(2))->method('evaluate')->willReturnCallback(static function (array $context, int $buyer): array {
            if ($buyer === 18) {
                throw new LocalizedException(__('Customer-specific details.'));
            }
            self::assertSame(17, $buyer);
            return self::prices(3.5, 3.25);
        });
        $config = $this->createMock(Config::class);
        $config->expects(self::never())->method('isEnabled');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage($error);
        (new Forecast($impact, $demand, $config))->run(20, 'pending-snapshot', 12, $mode, 30, '');
    }

    public static function invalidLines(): iterable
    {
        yield 'CSV row number' => ['sample', 'Check the buyer, product and quantity on demand row 3 against both revisions.'];
        yield 'private history line' => ['history', 'An order line could not be repriced. Check the current customers, SKUs and website assignments.'];
    }

    public function testStaleContextAtStartStopsBeforeReadingDemand(): void
    {
        $impact = $this->createMock(Impact::class);
        $impact->expects(self::once())->method('prepare')->willThrowException(
            new LocalizedException(__('The current or pending price list changed.'))
        );
        $demand = $this->createMock(Demand::class);
        $demand->expects(self::never())->method('sample');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('The current or pending price list changed.');
        (new Forecast($impact, $demand, $this->createStub(Config::class)))->run(20, 'pending-snapshot', 12, 'sample', 30, '');
    }

    public function testStaleContextAfterPricingDiscardsTheResultAndPropagatesItsError(): void
    {
        $impact = $this->preparedImpact();
        $impact->expects(self::once())->method('evaluate')->willReturn(self::prices(3.5, 3.25));
        $impact->expects(self::once())->method('assertCurrent')->with(self::CONTEXT)->willThrowException(
            new LocalizedException(__('The active price list changed. Refresh the review before simulating again.'))
        );
        $demand = $this->createStub(Demand::class);
        $demand->method('sample')->willReturn([
            'rows' => [['customer_id' => 17, 'sku' => 'SKU-01', 'qty' => '1.0000', 'occurrences' => 1]],
            'truncated' => false
        ]);
        $config = $this->createMock(Config::class);
        $config->expects(self::never())->method('isEnabled');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('The active price list changed. Refresh the review before simulating again.');
        (new Forecast($impact, $demand, $config))->run(20, 'pending-snapshot', 12, 'sample', 30, '');
    }

    private function preparedImpact(): Impact
    {
        $impact = $this->createMock(Impact::class);
        $impact->expects(self::once())->method('prepare')->willReturn(self::CONTEXT);
        $impact->expects(self::once())->method('prepareDemand')->willReturnArgument(0);
        return $impact;
    }

    private static function prices(float $before, float $after, string $beforeSource = 'this_list', string $afterSource = 'this_list'): array
    {
        return [
            'before' => ['price' => $before, 'source' => $beforeSource],
            'after' => ['price' => $after, 'source' => $afterSource]
        ];
    }
}
