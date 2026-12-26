<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\PriceList;

use KramKit\CustomerSpecificPricing\Model\Agreement\InputValidator;
use KramKit\CustomerSpecificPricing\Model\PriceList\Impact;
use KramKit\CustomerSpecificPricing\Model\PriceList\Manager;
use KramKit\CustomerSpecificPricing\Model\Pricing\AgreementLookup;
use KramKit\CustomerSpecificPricing\Model\Pricing\Calculator;
use KramKit\CustomerSpecificPricing\Model\Pricing\Simulator;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImpactTest extends TestCase
{
    private const SKU = ' Artikel-É ';
    private const SNAPSHOT = 'pending-snapshot';

    #[DataProvider('scenarios')]
    public function testSimulatesOnlyTheSelectedBuyerAndExactProduct(
        array $activeRows,
        array $draftChanges,
        array $previousChanges,
        array $catalog,
        string $qty,
        array $before,
        array $after
    ): void {
        $manager = $this->manager($draftChanges, $previousChanges);
        $store = $this->store();
        $simulator = $this->createMock(Simulator::class);
        $simulator->expects(self::once())->method('catalog')->with(12, 24, self::SKU, $qty)->willReturn($catalog + [
            'currency' => 'CAD', 'regular' => 20.0, 'native' => 16.0, 'currency_rate' => 1.0,
            'product_id' => 36, 'enabled' => false,
        ]);
        $lookup = $this->createMock(AgreementLookup::class);
        $lookup->expects(self::atLeastOnce())->method('active')->with($store, 24, [36])->willReturn([
            36 => $activeRows, 42 => [self::row(90, '0.2500') + ['price_list_id' => null]],
        ]);
        $result = $this->impact($manager, $store, $simulator, $lookup)->run(20, self::SNAPSHOT, 12, 24, self::SKU, $qty);
        self::assertSame(['price' => $before[0], 'source' => $before[1]], $result['before']);
        self::assertSame(['price' => $after[0], 'source' => $after[1]], $result['after']);
        self::assertSame(round($after[0] - $before[0], 4), $result['difference']);
        self::assertSame('CAD', $result['currency']);
        self::assertSame($catalog['enabled'] ?? false, $result['enabled']);
        self::assertMatchesRegularExpression('/\A[0-9-]{10} [0-9:]{8}\z/', $result['evaluated_at']);
    }

    public function testDemandBatchesOnlyAssignedBuyersAndExactProductsAtTheSameTime(): void
    {
        $otherSku = 'item-2';
        $manager = $this->manager([
            'customer_ids' => [24, 48],
            'rows' => [
                self::row(54, '10.0000'),
                self::row(55, '9.0000', ['sku' => $otherSku, 'product_id' => '42']),
            ],
        ]);
        $store = $this->store();
        $rows = [
            ['customer_id' => 24, 'sku' => self::SKU, 'qty' => '1.0000'],
            ['customer_id' => 24, 'sku' => self::SKU, 'qty' => '5.0000'],
            ['customer_id' => 24, 'sku' => $otherSku, 'qty' => '1.0000'],
            ['customer_id' => 48, 'sku' => self::SKU, 'qty' => '1.0000'],
            ['customer_id' => 72, 'sku' => self::SKU, 'qty' => '1.0000'],
            ['customer_id' => 24, 'sku' => 'ITEM-2', 'qty' => '1.0000'],
        ];
        $baseline = [
            'currency' => 'CAD', 'regular' => 20.0, 'native' => 16.0, 'currency_rate' => 1.0,
            'product_id' => 36, 'enabled' => true,
        ];
        $simulator = $this->createMock(Simulator::class);
        $simulator->expects(self::never())->method('catalog');
        $simulator->expects(self::once())->method('catalogBatch')->with(12, array_slice($rows, 0, 4))->willReturn([
            24 => [
                self::SKU => ['1.0000' => $baseline, '5.0000' => ['native' => 5.0] + $baseline],
                $otherSku => ['1.0000' => ['product_id' => 42] + $baseline],
            ],
            48 => [self::SKU => ['1.0000' => $baseline]],
        ]);
        $lookup = $this->createMock(AgreementLookup::class);
        $impact = $this->impact($manager, $store, $simulator, $lookup);
        $context = $impact->prepare(20, self::SNAPSHOT, 12);
        $calls = [];
        $lookup->expects(self::exactly(2))->method('active')->willReturnCallback(
            static function ($scope, int $buyer, array $ids, int $at) use (&$calls, $context, $store): array {
                self::assertSame($store, $scope);
                self::assertSame($context['at'], $at);
                $calls[$buyer] = $ids;
                return $buyer === 24 ? [36 => [self::row(50, '6.0000')]] : [];
            }
        );
        $batch = $impact->prepareDemand($context, $rows);
        self::assertSame([24 => [36, 42], 48 => [36]], $calls);
        self::assertSame(6.0, $impact->evaluate($batch, 24, self::SKU, '1.0000')['after']['price']);
        self::assertSame(5.0, $impact->evaluate($batch, 24, self::SKU, '5.0000')['after']['price']);
        self::assertSame(9.0, $impact->evaluate($batch, 24, $otherSku, '1.0000')['after']['price']);
        self::assertSame(10.0, $impact->evaluate($batch, 48, self::SKU, '1.0000')['after']['price']);
        $this->expectException(LocalizedException::class);
        $impact->evaluate($batch, 48, self::SKU, '5.0000');
    }

    public static function scenarios(): iterable
    {
        $current = self::row(45, '8.0000') + ['price_list_id' => '18'];
        $other = self::row(30, '11.0000') + ['price_list_id' => '16'];
        $direct = self::row(32, '10.5000') + ['price_list_id' => null];
        yield 'replacement with a positive difference' => [
            [$other, $current], [], [], [], '1', [8.0, 'this_list'], [10.0, 'this_list'],
        ];
        yield 'removed buyer with an individual agreement' => [
            [$direct, $current], ['customer_ids' => [48]], [], [], '1', [8.0, 'this_list'], [10.5, 'other'],
        ];
        yield 'removed SKU with another active list' => [
            [$other, $current], ['rows' => [self::row(55, '10.0000', ['sku' => 'Different'])]], [], [],
            '1', [8.0, 'this_list'], [11.0, 'other'],
        ];
        yield 'added buyer with signed savings' => [
            [$other], [], ['customer_ids' => [48]], [], '1', [11.0, 'other'], [10.0, 'this_list'],
        ];
        yield 'first revision retains individual pricing' => [
            [$direct], ['previous_id' => null], [], [], '1', [10.5, 'other'], [10.0, 'this_list'],
        ];
        yield 'native final price is lower' => [
            [$other, $current], [], [], ['native' => 7.0, 'enabled' => true], '1', [7.0, 'native'], [7.0, 'native'],
        ];
        yield 'native wins a tie' => [
            [$other, $current], [], [], ['native' => 10.0], '1', [8.0, 'this_list'], [10.0, 'native'],
        ];
        yield 'threshold and UTC windows with an active percent break off regular price' => [
            [$other, $current], ['rows' => [
                self::row(55, '2.0000', ['starts_at' => '2999-01-01 00:00:00']),
                self::row(56, '1.0000', ['ends_at' => '2000-01-01 00:00:00']),
                self::row(57, '60.0000', ['price_type' => 'percent', 'min_qty' => '4.1000',
                    'starts_at' => '2000-01-01 00:00:00', 'ends_at' => '2999-01-01 00:00:00']),
                self::row(58, '0.5000', ['min_qty' => '4.1001']),
                self::row(59, '0.2500', ['sku' => 'Different']),
            ]], [], [], '4.1000', [8.0, 'this_list'], [8.0, 'this_list'],
        ];
        yield 'individual agreement wins a tie at the same threshold before any list' => [
            [self::row(70, '10.0000') + ['price_list_id' => null], $current], [], [], [],
            '5', [8.0, 'this_list'], [10.0, 'other'],
        ];
        yield 'higher quantity break wins an agreement tie' => [
            [self::row(70, '10.0000') + ['price_list_id' => null], $current],
            ['rows' => [self::row(55, '10.0000', ['min_qty' => '5.0000'])]], [], [],
            '5', [8.0, 'this_list'], [10.0, 'this_list'],
        ];
        yield 'actual currency rate rejects a free converted unit' => [
            [$other, $current], ['rows' => [self::row(55, '0.0100')]], [], ['currency_rate' => 0.1],
            '1', [8.0, 'this_list'], [11.0, 'other'],
        ];
    }

    #[DataProvider('invalidScopes')]
    public function testRejectsUnknownCustomerOrStaleScopeBeforeRunningPricing(
        array $draftChanges,
        array $previousChanges,
        ?array $current,
        string $snapshot,
        int $websiteId,
        int $customerId,
        string $sku
    ): void {
        $simulator = $this->createMock(Simulator::class);
        $simulator->expects(self::never())->method('catalog');
        $lookup = $this->createMock(AgreementLookup::class);
        $lookup->expects(self::never())->method('active');
        $impact = $this->impact($this->manager($draftChanges, $previousChanges, $current), $this->store($websiteId), $simulator, $lookup);
        $this->expectException(LocalizedException::class);
        $impact->run(20, $snapshot, 12, $customerId, $sku, '1');
    }

    public static function invalidScopes(): iterable
    {
        yield 'wrong website' => [[], [], null, self::SNAPSHOT, 6, 24, self::SKU];
        yield 'buyer outside both revisions' => [[], [], null, self::SNAPSHOT, 3, 99, self::SKU];
        yield 'SKU case mismatch' => [[], [], null, self::SNAPSHOT, 3, 24, ' artikel-É '];
        yield 'SKU whitespace mismatch' => [[], [], null, self::SNAPSHOT, 3, 24, 'Artikel-É'];
        yield 'stale form' => [[], [], null, 'old-snapshot', 3, 24, self::SKU];
        yield 'draft was published' => [['status' => 'active'], [], null, self::SNAPSHOT, 3, 24, self::SKU];
        yield 'invalid draft' => [['can_publish' => false], [], null, self::SNAPSHOT, 3, 24, self::SKU];
        yield 'stale active revision' => [[], [], [['list_id' => 19]], self::SNAPSHOT, 3, 24, self::SKU];
        yield 'multiple active revisions' => [[], [], [['list_id' => 18], ['list_id' => 19]], self::SNAPSHOT, 3, 24, self::SKU];
        yield 'no predecessor but an active revision exists' => [
            ['previous_id' => null], [], [['list_id' => 18]], self::SNAPSHOT, 3, 24, self::SKU,
        ];
        yield 'previous revision belongs to another list' => [[], ['code' => 'other'], null, self::SNAPSHOT, 3, 24, self::SKU];
    }

    public function testRejectsReusedSkuWithADifferentProductIdBeforeLookup(): void
    {
        $simulator = $this->createStub(Simulator::class);
        $simulator->method('catalog')->willReturn(['product_id' => 42]);
        $lookup = $this->createMock(AgreementLookup::class);
        $lookup->expects(self::never())->method('active');
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('The exact SKU no longer matches a product on either revision.');
        $this->impact($this->manager(), $this->store(), $simulator, $lookup)->run(20, self::SNAPSHOT, 12, 24, self::SKU, '1');
    }

    public function testRejectsResultWhenThePredecessorChangesDuringSimulation(): void
    {
        $store = $this->store();
        $manager = $this->createStub(Manager::class);
        $reads = 0;
        $manager->method('detail')->willReturnCallback(static function (int $listId) use (&$reads): array {
            return $listId === 20 ? self::draft() : self::previous(['snapshot' => (string) ++$reads]);
        });
        $manager->method('search')->willReturnCallback(
            static fn ($page, $websiteId, $code, $customerId, $sku, $status): array => [['list_id' => $status === 'active' ? 18 : 20]]
        );
        $simulator = $this->createStub(Simulator::class);
        $simulator->method('catalog')->willReturn([
            'currency' => 'CAD', 'regular' => 20.0, 'native' => 16.0, 'currency_rate' => 1.0,
            'product_id' => 36, 'enabled' => false,
        ]);
        $lookup = $this->createStub(AgreementLookup::class);
        $lookup->method('active')->willReturn([]);
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('The active price list changed.');
        $this->impact($manager, $store, $simulator, $lookup)->run(20, self::SNAPSHOT, 12, 24, self::SKU, '1');
    }

    private function impact(Manager $manager, Store $store, Simulator $simulator, AgreementLookup $lookup): Impact
    {
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        return new Impact($manager, $stores, new InputValidator(), $simulator, $lookup, new Calculator());
    }

    private function store(int $websiteId = 3): Store
    {
        $store = $this->createStub(Store::class);
        $store->method('getWebsiteId')->willReturn($websiteId);
        $store->method('getBaseCurrencyCode')->willReturn('CAD');
        return $store;
    }

    private function manager(array $draftChanges = [], array $previousChanges = [], ?array $current = null): Manager
    {
        $draft = self::draft($draftChanges);
        $manager = $this->createStub(Manager::class);
        $manager->method('detail')->willReturnMap([[20, $draft], [18, self::previous($previousChanges)]]);
        $manager->method('search')->willReturnMap([
            [1, 3, 'wholesale', null, null, 'active', $current ?? ($draft['previous_id'] ? [['list_id' => 18]] : [])],
            [1, 3, 'wholesale', null, null, 'pending', [['list_id' => 20]]],
        ]);
        return $manager;
    }

    private static function draft(array $changes = []): array
    {
        return $changes + [
            'list_id' => 20, 'previous_id' => '18', 'website_id' => '3', 'currency_code' => 'CAD', 'code' => 'wholesale',
            'status' => 'pending', 'can_publish' => true, 'snapshot' => self::SNAPSHOT, 'customer_ids' => [24],
            'rows' => [self::row(55, '10.0000')],
        ];
    }

    private static function previous(array $changes): array
    {
        return $changes + [
            'list_id' => 18, 'website_id' => '3', 'currency_code' => 'CAD', 'code' => 'wholesale', 'status' => 'active',
            'snapshot' => 'active-snapshot', 'customer_ids' => [24], 'rows' => [self::row(45, '8.0000')],
        ];
    }

    private static function row(int $id, string $value, array $changes = []): array
    {
        return $changes + [
            'agreement_id' => $id, 'product_id' => '36', 'sku' => self::SKU, 'min_qty' => '1.0000',
            'price_type' => 'fixed', 'price_value' => $value, 'starts_at' => null, 'ends_at' => null,
        ];
    }
}
