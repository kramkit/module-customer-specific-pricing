<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\PriceBook;

use KramKit\CustomerSpecificPricing\Model\Config;
use KramKit\CustomerSpecificPricing\Model\PriceBook\Book;
use KramKit\CustomerSpecificPricing\Model\PriceBook\Schedule;
use KramKit\CustomerSpecificPricing\Model\Pricing\AgreementLookup;
use KramKit\CustomerSpecificPricing\Model\Pricing\CatalogOffers;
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

final class BookTest extends TestCase
{
    private function book(
        AgreementLookup $lookup,
        bool $enabled = true,
        int $website = 1,
        bool $global = false,
        int $tiers = 0
    ): Book {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(3);
        $store->method('getWebsiteId')->willReturn(1);
        $store->method('getBaseCurrencyCode')->willReturn('EUR');
        $store->method('getCurrentCurrencyRate')->willReturn(1.0);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $config = $this->createStub(Config::class);
        $config->method('isPriceBookEnabled')->willReturn($enabled);
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getWebsiteId')->willReturn($website);
        $customer->method('getGroupId')->willReturn(8);
        $accounts = $this->createStub(CustomerRepositoryInterface::class);
        $accounts->method('getById')->willReturn($customer);
        $scope = $this->createStub(Share::class);
        $scope->method('isGlobalScope')->willReturn($global);
        $offers = $this->createStub(CatalogOffers::class);
        $offers->method('standaloneIds')->willReturn($this->createStub(Select::class));
        $offers->method('visibleProducts')->willReturnCallback(function ($store, $buyer, $group, array $ids): array {
            self::assertSame(11, $buyer);
            self::assertSame(8, $group);
            $products = [];
            foreach (array_reverse($ids) as $id) {
                if ($id !== 2) {
                    $product = $this->createStub(Product::class);
                    $product->method('getSku')->willReturn('SKU-' . $id);
                    $products[$id] = $product;
                }
            }
            return $products;
        });
        $schedule = $this->createStub(Schedule::class);
        $schedule->method('item')->willReturnCallback(static fn (Product $product): ?array =>
            $product->getSku() === 'SKU-4' ? null : [
                'sku' => $product->getSku(), 'product' => $product, 'breaks' => array_fill(0, $tiers, [])
            ]
        );
        return new Book($stores, $config, $accounts, $scope, $lookup, $offers, $schedule, $this->createStub(TaxConfig::class));
    }

    #[DataProvider('invalidRequests')]
    public function testNoPricingQueriesForInvalidOrUnauthorizedRequests(array $request, array $options = []): void
    {
        $lookup = $this->createMock(AgreementLookup::class);
        $lookup->expects(self::never())->method('productIds');
        $lookup->expects(self::never())->method('active');
        $book = $this->book($lookup, ...$options);
        $this->expectException(LocalizedException::class);
        $book->page(...$request);
    }

    public static function invalidRequests(): iterable
    {
        yield 'guest' => [[0]];
        yield 'disabled' => [[11], ['enabled' => false]];
        yield 'wrong website' => [[11], ['website' => 2]];
        foreach (['0', '-1', '1.00001', '1e1', ' 5', '1.', '100000000'] as $value) {
            yield 'quantity ' . $value => [[11, $value]];
        }
        foreach ([' ', str_repeat('x', 65), "SKU\n", "\xff"] as $value) {
            yield [[11, '1', $value]];
        }
        yield 'negative cursor' => [[11, '1', '', -1]];
        yield 'overflow' => [[11, '1', '', 4294967296]];
        yield 'page too large' => [[11, '1', '', 0, 21]];
        yield 'empty page' => [[11, '1', '', 0, 0]];
    }

    public function testPaginationUsesLastVisibleItemOnlyWithGlobalSharing(): void
    {
        $lookup = $this->createMock(AgreementLookup::class);
        $batches = [];
        $lookup->expects(self::exactly(3))->method('productIds')->willReturnCallback(
            static function (Store $store, int $buyer, int $after, int $batch) use (&$batches): array {
                $batches[] = [$after, $batch];
                return array_slice(array_filter(range(1, 5), static fn (int $id): bool => $id > $after), 0, $batch);
            }
        );
        $lookup->expects(self::exactly(3))->method('active')->willReturnCallback(
            static fn ($store, $buyer, $ids): array => array_fill_keys($ids, [['price' => 4]])
        );
        $service = $this->book($lookup, website: 2, global: true);
        $first = $service->page(11, '0001.2000', '', 0, 2);
        self::assertSame(['SKU-1', 'SKU-3'], array_column($first['items'], 'sku'));
        self::assertSame('1.2', $first['quantity']);
        self::assertSame('EUR', $first['currency']);
        self::assertSame(3, $first['next_after']);
        $second = $service->page(11, '1.2', '', $first['next_after'], 2);
        self::assertSame(['SKU-5'], array_column($second['items'], 'sku'));
        self::assertNull($second['next_after']);
        self::assertSame([[0, 3], [3, CatalogOffers::LIMIT], [3, 3]], $batches);
    }

    public function testDensePageLoadsOnlyOneCandidateBeyondPageSize(): void
    {
        $lookup = $this->createMock(AgreementLookup::class);
        $ids = range(101, 101 + Book::PAGE_SIZE);
        $lookup->expects(self::once())->method('productIds')
            ->with(self::anything(), 11, 100, Book::PAGE_SIZE + 1)->willReturn($ids);
        $lookup->expects(self::once())->method('active')->with(self::anything(), 11, $ids)
            ->willReturn(array_fill_keys($ids, [['price' => 4]]));

        $page = $this->book($lookup)->page(11, after: 100);

        self::assertSame(
            array_map(static fn (int $id): string => 'SKU-' . $id, range(101, 120)),
            array_column($page['items'], 'sku')
        );
        self::assertSame(120, $page['next_after']);
    }

    #[DataProvider('sparseScans')]
    public function testSparsePageChecksAtMostFiveHundredCandidates(?int $visibleId): void
    {
        $lookup = $this->createMock(AgreementLookup::class);
        $batches = [];
        $lookup->expects(self::exactly(11))->method('productIds')->willReturnCallback(
            static function (Store $store, int $buyer, int $after, int $batch) use (&$batches): array {
                $batches[] = [$after, $batch];
                return range($after + 1, $after + $batch);
            }
        );
        $lookup->expects(self::exactly(11))->method('active')->willReturnCallback(
            static fn (Store $store, int $buyer, array $ids): array =>
                in_array($visibleId, $ids, true) ? [$visibleId => [['price' => 4]]] : []
        );
        $expected = [[0, 21]];
        foreach (range(21, 421, 50) as $after) {
            $expected[] = [$after, 50];
        }
        $expected[] = [471, 29];

        try {
            $page = $this->book($lookup)->page(11);
        } catch (LocalizedException $exception) {
            self::assertNull($visibleId);
            self::assertSame('Enter an exact SKU to narrow this price search.', $exception->getMessage());
            self::assertSame($expected, $batches);
            return;
        }

        self::assertNotNull($visibleId);
        self::assertSame(['SKU-' . $visibleId], array_column($page['items'], 'sku'));
        self::assertSame($visibleId, $page['next_after']);
        self::assertSame($expected, $batches);
    }

    public static function sparseScans(): iterable
    {
        yield 'all candidates hidden' => [null];
        yield 'only the final candidate is visible' => [500];
    }

    public function testDownloadRejectsPartialResultsAndReleasesModels(): void
    {
        $lookup = $this->createStub(AgreementLookup::class);
        $lookup->method('productIds')->willReturnCallback(
            static fn (Store $store, int $buyer, int $after, int $batch): array => match ($batch) {
                CatalogOffers::LIMIT => [1, 2, 3],
                1 => [1],
            }
        );
        $lookup->method('active')->willReturn([1 => [[]], 2 => [[]], 3 => [[]]]);
        $download = $this->book($lookup)->download(11);
        self::assertNull($download['next_after']);
        self::assertSame(['SKU-1', 'SKU-3'], array_column($download['items'], 'sku'));
        self::assertArrayNotHasKey('product', $download['items'][0]);
        self::assertSame([], $this->book($lookup)->download(11, '1', 'sku-1')['items']);
        $this->expectException(LocalizedException::class);
        $this->book($lookup, tiers: 5000)->download(11);
    }
}
