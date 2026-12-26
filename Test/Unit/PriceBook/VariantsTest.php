<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\PriceBook;

use KramKit\CustomerSpecificPricing\Model\Config;
use KramKit\CustomerSpecificPricing\Model\PriceBook\Book;
use KramKit\CustomerSpecificPricing\Model\PriceBook\Schedule;
use KramKit\CustomerSpecificPricing\Model\PriceBook\Variants;
use KramKit\CustomerSpecificPricing\Model\Pricing\AgreementLookup;
use KramKit\CustomerSpecificPricing\Model\Pricing\CatalogOffers;
use KramKit\CustomerSpecificPricing\Model\Pricing\VariantCatalog;
use Magento\Catalog\Model\Product;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Model\Config\Share;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Tax\Model\Config as TaxConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VariantsTest extends TestCase
{
    private const BUYER = 11;
    private const GROUP = 8;
    private const PARENT_SKU = 'Parent-É';
    private const PRICES = [['price_value' => '4.0000']];

    private Store $store;
    private VariantCatalog $catalog;
    private AgreementLookup $lookup;
    private Schedule $schedule;

    protected function setUp(): void
    {
        $this->store = $this->createStub(Store::class);
        $this->store->method('getId')->willReturn(3);
        $this->store->method('getWebsiteId')->willReturn(2);
        $this->store->method('getBaseCurrencyCode')->willReturn('EUR');
        $this->store->method('getCurrentCurrencyRate')->willReturn(1.5);
        $this->catalog = $this->createMock(VariantCatalog::class);
        $this->lookup = $this->createMock(AgreementLookup::class);
        $this->schedule = $this->createStub(Schedule::class);
    }

    #[DataProvider('invalidRequests')]
    public function testInvalidOrUnauthorizedRequestsDoNotReachCatalog(
        string $message,
        array $request,
        array $account = []
    ): void {
        $this->catalog->expects(self::never())->method('parent');
        $this->lookup->expects(self::never())->method('productIds');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage($message);
        $this->service(...$account)->page(...$request);
    }

    public static function invalidRequests(): iterable
    {
        $unavailable = 'Quick order is unavailable for this account.';
        $invalid = 'Check the exact parent SKU and quantity.';
        yield 'guest' => [$unavailable, [0, self::PARENT_SKU]];
        yield 'disabled' => [$unavailable, [self::BUYER, self::PARENT_SKU], ['enabled' => false]];
        yield 'different website' => [$unavailable, [self::BUYER, self::PARENT_SKU], ['website' => 9]];
        foreach (['0', '-1', '1.00001', '1e1', ' 5', '100000000'] as $quantity) {
            yield 'quantity ' . $quantity => [$invalid, [self::BUYER, self::PARENT_SKU, $quantity]];
        }
        yield 'empty SKU' => [$invalid, [self::BUYER, '']];
        yield 'blank SKU' => [$invalid, [self::BUYER, " \u{00a0}"]];
        yield 'control character' => [$invalid, [self::BUYER, "SKU\n"]];
        yield 'invalid UTF-8' => [$invalid, [self::BUYER, "\xff"]];
        yield 'SKU exceeds character limit' => [$invalid, [self::BUYER, str_repeat('É', 65)]];
        yield 'negative cursor' => [$invalid, [self::BUYER, self::PARENT_SKU, '1', -1]];
        yield 'cursor overflow' => [$invalid, [self::BUYER, self::PARENT_SKU, '1', 4294967296]];
        yield 'blank variant SKU' => [$invalid, [self::BUYER, self::PARENT_SKU, '1', 0, ' ']];
        yield 'invalid variant SKU' => [$invalid, [self::BUYER, self::PARENT_SKU, '1', 0, "Variant\n"]];
        yield 'empty page' => [$invalid, [self::BUYER, self::PARENT_SKU, '1', 0, '', 0]];
        yield 'page exceeds maximum' => [$invalid, [self::BUYER, self::PARENT_SKU, '1', 0, '', Book::PAGE_SIZE + 1]];
    }

    public function testInaccessibleParentReturnsEmptyResultWithNormalizedQuantity(): void
    {
        $this->catalog->expects(self::once())->method('parent')->with($this->store, self::BUYER, ' Parent-É ')
            ->willReturn(null);
        $this->catalog->expects(self::never())->method('childIds');
        $this->lookup->expects(self::never())->method('productIds');

        self::assertSame([
            'items' => [], 'next_after' => null, 'quantity' => '1.25', 'currency' => 'EUR', 'includes_tax' => true,
        ], $this->service(website: 9, global: true)->page(self::BUYER, ' Parent-É ', '0001.2500'));
    }

    public function testNoLinkedAgreementReturnsEmptyResult(): void
    {
        $parent = $this->createStub(Product::class);
        $links = $this->createStub(Select::class);
        $this->catalog->expects(self::once())->method('parent')->with($this->store, self::BUYER, self::PARENT_SKU)
            ->willReturn($parent);
        $this->catalog->expects(self::once())->method('childIds')->with($parent)->willReturn($links);
        $this->lookup->expects(self::once())->method('productIds')
            ->with($this->store, self::BUYER, 4294967295, Book::PAGE_SIZE + 1, $links)->willReturn([]);
        $this->lookup->expects(self::never())->method('active');
        $this->catalog->expects(self::never())->method('choices');

        $page = $this->service()->page(self::BUYER, self::PARENT_SKU, '1', 4294967295);
        self::assertSame([], $page['items']);
        self::assertNull($page['next_after']);
    }

    #[DataProvider('pageLimits')]
    public function testPagesUseOnlyLinkedVisibleWinningOffersAndResumeAfterLastDisplayedVariant(
        int $pageSize,
        array $expectedIds,
        array $candidateIds,
        array $expectedBatches
    ): void {
        $parent = $this->createStub(Product::class);
        $links = $this->createStub(Select::class);
        $cursor = $expectedIds[array_key_last($expectedIds)];
        $this->catalog->expects(self::exactly(2))->method('parent')->with($this->store, self::BUYER, self::PARENT_SKU)
            ->willReturn($parent);
        $this->catalog->expects(self::exactly(2))->method('childIds')->with($parent)->willReturn($links);
        $batches = [];
        $this->lookup->expects(self::exactly(count($expectedBatches)))->method('productIds')
            ->with($this->store, self::BUYER, self::anything(), self::anything(), $links)
            ->willReturnCallback(static function (Store $store, int $buyer, int $after, int $limit) use (&$batches, $candidateIds): array {
                $batches[] = [$after, $limit];
                $remaining = array_filter($candidateIds, static fn (int $id): bool => $id > $after);
                return array_slice($remaining, 0, $limit);
            });
        $this->lookup->expects(self::exactly(3))->method('active')->with($this->store, self::BUYER, self::anything())
            ->willReturnCallback(static fn (Store $store, int $buyer, array $ids): array =>
                array_diff_key(array_fill_keys($ids, self::PRICES), [21 => true]));
        $this->catalog->expects(self::exactly(3))->method('choices')
            ->with($this->store, self::BUYER, self::GROUP, $parent, self::anything())
            ->willReturnCallback(function (Store $store, int $buyer, int $group, Product $product, array $ids): array {
                self::assertNotContains(21, $ids);
                $choices = [];
                foreach (array_reverse(array_diff($ids, [2, 23, 25])) as $id) {
                    $choices[$id] = ['product' => $this->variant($id)];
                }
                return $choices;
            });
        $this->schedule->method('item')->willReturnCallback(
            static function (Product $product, string $quantity, array $prices, float $rate): ?array {
                self::assertSame('2.5', $quantity);
                self::assertSame(self::PRICES, $prices);
                self::assertSame(1.5, $rate);
                return $product->getId() === 3 ? null : ['sku' => $product->getSku()];
            }
        );

        $service = $this->service();
        $first = $service->page(self::BUYER, self::PARENT_SKU, '02.5000', limit: $pageSize);
        self::assertCount($pageSize, $first['items']);
        self::assertSame(array_map(self::sku(...), $expectedIds), array_column($first['items'], 'sku'));
        self::assertSame($cursor, $first['next_after']);
        $second = $service->page(self::BUYER, self::PARENT_SKU, '2.5', $first['next_after'], limit: $pageSize);
        self::assertSame([self::sku(26)], array_column($second['items'], 'sku'));
        self::assertNull($second['next_after']);
        self::assertSame($expectedBatches, $batches);
    }

    public static function pageLimits(): iterable
    {
        yield 'full page' => [Book::PAGE_SIZE, [1, ...range(4, 20), 22, 24], range(1, 26), [[0, 21], [21, 50], [24, 21]]];
        yield 'smaller page' => [2, [1, 4], [1, 2, 3, 4, 23, 25, 26], [[0, 3], [3, 50], [4, 3], [26, 50]]];
    }

    public function testDensePageLoadsOnlyOneCandidateBeyondPageSize(): void
    {
        $parent = $this->createStub(Product::class);
        $links = $this->createStub(Select::class);
        $ids = [12, 13, 14, 15];
        $this->catalog->expects(self::once())->method('parent')->willReturn($parent);
        $this->catalog->expects(self::once())->method('childIds')->willReturn($links);
        $this->lookup->expects(self::once())->method('productIds')
            ->with($this->store, self::BUYER, 11, 4, $links)->willReturn($ids);
        $this->lookup->expects(self::once())->method('active')->with($this->store, self::BUYER, $ids)
            ->willReturn(array_fill_keys($ids, self::PRICES));
        $this->catalog->expects(self::once())->method('choices')->with($this->store, self::BUYER, self::GROUP, $parent, $ids)
            ->willReturn(array_combine($ids, array_map(fn (int $id): array => ['product' => $this->variant($id)], $ids)));
        $this->schedule->method('item')->willReturnCallback(static fn (Product $product): array => ['sku' => $product->getSku()]);

        $page = $this->service()->page(self::BUYER, self::PARENT_SKU, after: 11, limit: 3);

        self::assertSame(array_map(self::sku(...), [12, 13, 14]), array_column($page['items'], 'sku'));
        self::assertSame(14, $page['next_after']);
    }

    public function testExactVariantFilterScopesLookupAndDoesNotPageToAnotherSku(): void
    {
        $parent = $this->createStub(Product::class);
        $filtered = $this->createStub(Select::class);
        $sku = 'Variant-É';
        $options = [['label' => 'Couleur', 'value' => 'Bleu']];
        $this->catalog->expects(self::once())->method('parent')->with($this->store, self::BUYER, self::PARENT_SKU)
            ->willReturn($parent);
        $this->catalog->expects(self::once())->method('childIds')->with($parent, $sku)->willReturn($filtered);
        $this->lookup->expects(self::once())->method('productIds')
            ->with($this->store, self::BUYER, 7, CatalogOffers::LIMIT, $filtered)->willReturn([9, 12]);
        $this->lookup->expects(self::once())->method('active')->with($this->store, self::BUYER, [9, 12])
            ->willReturn(array_fill_keys([9, 12], self::PRICES));
        $this->catalog->expects(self::once())->method('choices')->with($this->store, self::BUYER, self::GROUP, $parent, [9, 12])
            ->willReturn([
                9 => ['product' => $this->variant(9, $sku), 'variant_options' => $options],
                12 => ['product' => $this->variant(12, 'variant-É')],
            ]);
        $this->schedule->method('item')->willReturnCallback(static fn (Product $product): array => ['sku' => $product->getSku()]);

        $page = $this->service()->page(self::BUYER, self::PARENT_SKU, '1', 7, $sku, 1);
        self::assertSame([['sku' => $sku, 'variant_options' => $options]], $page['items']);
        self::assertNull($page['next_after']);
    }

    #[DataProvider('boundedScans')]
    public function testBoundedScanDoesNotExposeRestrictedCursor(?int $visibleId): void
    {
        $parent = $this->createStub(Product::class);
        $links = $this->createStub(Select::class);
        $this->catalog->expects(self::once())->method('parent')->willReturn($parent);
        $this->catalog->expects(self::once())->method('childIds')->with($parent)->willReturn($links);
        $batches = [];
        $this->lookup->expects(self::exactly(11))->method('productIds')
            ->with($this->store, self::BUYER, self::anything(), self::anything(), $links)
            ->willReturnCallback(static function (Store $store, int $buyer, int $after, int $limit) use (&$batches): array {
                $batches[] = [$after, $limit];
                return range($after + 1, $after + $limit);
            });
        $this->lookup->expects(self::exactly(11))->method('active')->willReturnCallback(
            static fn (Store $store, int $buyer, array $ids): array => array_fill_keys($ids, self::PRICES)
        );
        $this->catalog->expects(self::exactly(11))->method('choices')->with($this->store, self::BUYER, self::GROUP, $parent)
            ->willReturnCallback(fn (Store $store, int $buyer, int $group, Product $product, array $ids): array =>
                in_array($visibleId, $ids, true) ? [$visibleId => ['product' => $this->variant($visibleId)]] : []);
        $this->schedule->method('item')->willReturnCallback(static fn (Product $product): array => ['sku' => $product->getSku()]);

        $page = $this->service()->page(self::BUYER, self::PARENT_SKU);

        $expected = [[0, 21]];
        foreach (range(21, 421, 50) as $after) {
            $expected[] = [$after, 50];
        }
        $expected[] = [471, 29];
        self::assertSame($expected, $batches);
        self::assertSame($visibleId === null ? [] : [self::sku($visibleId)], array_column($page['items'], 'sku'));
        self::assertSame($visibleId, $page['next_after']);
    }

    public static function boundedScans(): iterable
    {
        yield 'all restricted' => [null];
        yield 'one displayed variant before restricted results' => [37];
        yield 'only the final candidate is visible' => [500];
    }

    private function service(bool $enabled = true, int $website = 2, bool $global = false): Variants
    {
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($this->store);
        $config = $this->createStub(Config::class);
        $config->method('isQuickOrderEnabled')->willReturn($enabled);
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getWebsiteId')->willReturn($website);
        $customer->method('getGroupId')->willReturn(self::GROUP);
        $accounts = $this->createStub(CustomerRepositoryInterface::class);
        $accounts->method('getById')->willReturn($customer);
        $scope = $this->createStub(Share::class);
        $scope->method('isGlobalScope')->willReturn($global);
        $tax = $this->createStub(TaxConfig::class);
        $tax->method('priceIncludesTax')->willReturn(true);
        return new Variants($stores, $config, $accounts, $scope, $this->lookup, $this->catalog, $this->schedule, $tax);
    }

    private function variant(int $id, ?string $sku = null): Product
    {
        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn($id);
        $product->method('getSku')->willReturn($sku ?? self::sku($id));
        return $product;
    }

    private static function sku(int $id): string
    {
        return 'Variant-' . $id;
    }
}
