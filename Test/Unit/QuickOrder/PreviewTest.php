<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\QuickOrder;

use KramKit\CustomerSpecificPricing\Model\Pricing\AgreementLookup;
use KramKit\CustomerSpecificPricing\Model\Pricing\Calculator;
use KramKit\CustomerSpecificPricing\Model\Pricing\CatalogOffers;
use KramKit\CustomerSpecificPricing\Model\Pricing\Eligibility;
use KramKit\CustomerSpecificPricing\Model\Pricing\QuoteTarget;
use KramKit\CustomerSpecificPricing\Model\Pricing\VariantCatalog;
use KramKit\CustomerSpecificPricing\Model\QuickOrder\Preview;
use KramKit\CustomerSpecificPricing\Model\QuickOrder\Sheet;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product as Products;
use Magento\CatalogInventory\Api\StockStateInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Model\Config\Share;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Magento\Quote\Model\Quote\Item\Option;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Tax\Model\Config as TaxConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PreviewTest extends TestCase
{
    #[DataProvider('invalidCarts')]
    public function testRejectsInvalidCartBeforeReadingCustomerOrPrices(array $options, int $buyer, array $lines): void
    {
        $service = $this->service($options, false, false);
        $this->expectException(LocalizedException::class);
        $service->build($buyer, $this->quote($options), $lines);
    }

    public static function invalidCarts(): iterable
    {
        $lines = [['line' => 1, 'sku' => 'A', 'qty' => '1']];
        yield 'guest identity' => [[], 0, $lines];
        yield 'another owner' => [['customer' => 12], 11, $lines];
        yield 'guest cart' => [['guest' => true], 11, $lines];
        yield 'multishipping' => [['multi' => true], 11, $lines];
        yield 'wrong store' => [['store' => 9], 11, $lines];
        yield 'inactive saved cart' => [['active' => false], 11, $lines];
        yield 'empty sheet' => [[], 11, []];
        yield 'oversized sheet' => [[], 11, array_fill(0, 51, $lines[0])];
    }

    public function testRejectsWrongWebsiteBeforeReadingPrices(): void
    {
        $options = ['website' => 9];
        $service = $this->service($options, false, true);
        $this->expectException(LocalizedException::class);
        $service->build(11, $this->quote(), [['line' => 1, 'sku' => 'A', 'qty' => '1']]);
    }

    public function testMergesQuantityAndUsesWinningVolumePriceWithRoundedUnitAndTotal(): void
    {
        $options = [
            'items' => [['id' => 31, 'product' => 5, 'qty' => '1.25']],
            'ids' => ['A' => 5],
            'products' => [5 => ['sku' => 'A', 'name' => 'Alpha', 'native' => 80.0]],
            'prices' => [5 => [
                ['agreement_id' => 22, 'min_qty' => '2', 'price_type' => 'fixed', 'price_value' => '12.34565'],
                ['agreement_id' => 21, 'min_qty' => '1', 'price_type' => 'fixed', 'price_value' => '70'],
            ]],
            'stock_args' => [[5, 2.125, 2.125, 1.25, 1]],
        ];
        $result = $this->service($options)->build(11, $this->quote($options), [
            ['line' => 4, 'sku' => 'A', 'qty' => '0.875'],
        ]);
        self::assertSame([
            'line' => 4, 'sku' => 'A', 'qty' => '0.875', 'name' => 'Alpha',
            'existing' => '1.25', 'quantity' => '2.125', 'unit_price' => '12.3457',
            'total' => '26.2400', 'error' => '',
        ], $result['review']['items'][0]);
        self::assertSame('26.2400', $result['review']['total']);
        self::assertSame('EUR', $result['review']['currency']);
        self::assertTrue($result['review']['includes_tax']);
        self::assertSame([5 => [
            'qty' => '0.875', 'quantity' => '2.125', 'price' => '12.3457', 'agreement_id' => 22,
        ]], $result['targets']);
        self::assertSame([17, [31 => [5, '1.25', null, null]], 'SAVE', 'EUR'], $result['cart']);
    }

    #[DataProvider('higherTiers')]
    public function testReviewingALowerTotalIsAlwaysOptional(string $amount, bool $available, bool $suggest): void
    {
        $sku = 'A, "wide"';
        $options = [
            'items' => [['id' => 31, 'product' => 5, 'qty' => '6']],
            'ids' => [$sku => 5, 'B' => 6],
            'products' => [
                5 => ['sku' => $sku, 'name' => 'Alpha', 'native' => 25.0],
                6 => ['sku' => 'B', 'name' => 'Beta', 'native' => 19.0],
            ],
            'prices' => [
                5 => [
                    ['agreement_id' => 22, 'min_qty' => '10', 'price_type' => 'fixed', 'price_value' => $amount],
                    $this->fixed(21, '19'),
                ],
                6 => [$this->fixed(30, '13')],
            ],
            'stock_args' => [[5, 9.0, 9.0, 6.0, 1]],
            'stock_error_at' => $available ? null : 10.0,
        ];
        if ($amount === '15') {
            $options['stock_args'][] = [5, 10.0, 10.0, 6.0, 1];
        }
        $options['stock_args'][] = [6, 2.0, 2.0, 0.0, 1];
        $result = $this->service($options)->build(11, $this->quote($options), [
            ['line' => 1, 'sku' => $sku, 'qty' => '3'], ['line' => 2, 'sku' => 'B', 'qty' => '2'],
        ]);
        self::assertSame('3', $result['targets'][5]['qty']);
        self::assertSame('9', $result['targets'][5]['quantity']);
        self::assertSame(21, $result['targets'][5]['agreement_id']);
        self::assertSame('197.0000', $result['review']['total']);
        if (!$suggest) {
            self::assertArrayNotHasKey('alternative', $result['review']);
            self::assertArrayNotHasKey('suggestion', $result['review']['items'][0]);
            return;
        }
        $alternative = $result['review']['alternative'];
        self::assertSame('21.0000', $alternative['saving']);
        self::assertSame('176.0000', $alternative['total']);
        self::assertSame([
            ['sku' => $sku, 'qty' => '4', 'line' => 1], ['sku' => 'B', 'qty' => '2', 'line' => 2],
        ], (new Sheet())->parse($alternative['sheet']));
    }

    public static function higherTiers(): iterable
    {
        yield 'larger order costs less' => ['15', true, true];
        yield 'more stock unavailable' => ['15', false, false];
        yield 'unit saving only' => ['18', true, false];
        yield 'same total' => ['17.10', true, false];
    }

    public function testReviewsTwoLinkedVariantsAndUsesTheExistingParentQuantityForSavings(): void
    {
        $parentSku = ' TEE, "Factory" ';
        $options = [
            'items' => $this->configurableCartItems(),
            'ids' => ['TEE-BLUE' => 5, 'TEE-RED' => 6, 'SINGLE' => 7],
            'products' => [7 => ['sku' => 'SINGLE', 'name' => 'Standalone', 'native' => 30.0]],
            'prices' => [
                5 => [
                    ['agreement_id' => 22, 'min_qty' => '10', 'price_type' => 'fixed', 'price_value' => '15'],
                    $this->fixed(21, '19'),
                ],
                6 => [$this->fixed(23, '8')],
                7 => [$this->fixed(24, '13')],
            ],
            'variant' => [
                'sku' => $parentSku, 'parent_id' => 90, 'name' => 'Configurable shirt', 'children' => [5, 6],
                'choices' => [
                    5 => ['sku' => 'TEE-BLUE', 'name' => 'Blue', 'native' => 60.0, 'attributes' => [93 => 10, 94 => 20]],
                    6 => ['sku' => 'TEE-RED', 'name' => 'Red', 'native' => 60.0, 'attributes' => [93 => 12, 94 => 20]],
                ],
            ],
            'stock_args' => [
                [5, 9.0, 9.0, 6.0, 1], [5, 10.0, 10.0, 6.0, 1], [6, 2.0, 2.0, 0.0, 1], [7, 1.0, 1.0, 0.0, 1],
            ],
        ];
        $result = $this->service($options)->build(11, $this->quote($options), [
            ['line' => 2, 'sku' => 'TEE-BLUE', 'qty' => '3', 'parent_sku' => $parentSku],
            ['line' => 3, 'sku' => 'TEE-RED', 'qty' => '2', 'parent_sku' => $parentSku],
            ['line' => 4, 'sku' => 'SINGLE', 'qty' => '1'],
        ]);

        self::assertSame([
            5 => [
                'qty' => '3', 'quantity' => '9', 'price' => '19.0000', 'agreement_id' => 21,
                'parent_id' => 90, 'super_attribute' => [93 => 10, 94 => 20],
            ],
            6 => [
                'qty' => '2', 'quantity' => '2', 'price' => '8.0000', 'agreement_id' => 23,
                'parent_id' => 90, 'super_attribute' => [93 => 12, 94 => 20],
            ],
            7 => ['qty' => '1', 'quantity' => '1', 'price' => '13.0000', 'agreement_id' => 24],
        ], $result['targets']);
        self::assertSame([31 => [90, '6', null, null], 32 => [5, '1', null, null, 31]], $result['cart'][1]);
        self::assertSame('6', $result['review']['items'][0]['existing']);
        self::assertSame($parentSku, $result['review']['items'][0]['parent_sku']);
        self::assertSame('Configurable shirt', $result['review']['items'][1]['parent_name']);
        self::assertSame('200.0000', $result['review']['total']);
        self::assertSame('179.0000', $result['review']['alternative']['total']);
        self::assertSame('21.0000', $result['review']['alternative']['saving']);
        self::assertSame([
            ['sku' => 'TEE-BLUE', 'qty' => '4', 'line' => 2, 'parent_sku' => $parentSku],
            ['sku' => 'TEE-RED', 'qty' => '2', 'line' => 3, 'parent_sku' => $parentSku],
            ['sku' => 'SINGLE', 'qty' => '1', 'line' => 4],
        ], (new Sheet())->parse($result['review']['alternative']['sheet']));
    }

    #[DataProvider('variantParents')]
    public function testParentRowsRequireALinkedChoiceEvenWhenChildIsVisibleStandalone(?int $parentId): void
    {
        $options = [
            'ids' => ['TEE-BLUE' => 5],
            'prices' => [5 => [$this->fixed(21, '19')]],
            'products' => [5 => ['sku' => 'TEE-BLUE', 'name' => 'Private child name', 'native' => 60.0]],
            'variant' => [
                'sku' => 'OTHER-TEE', 'parent_id' => $parentId, 'name' => 'Private parent name',
                'children' => [5], 'choices' => [],
            ],
        ];
        $result = $this->service($options)->build(11, $this->quote(), [
            ['line' => 2, 'sku' => 'TEE-BLUE', 'qty' => '3', 'parent_sku' => 'OTHER-TEE'],
        ]);

        self::assertSame([], $result['targets']);
        self::assertNull($result['review']['total']);
        $row = $result['review']['items'][0];
        self::assertSame('OTHER-TEE', $row['parent_sku']);
        self::assertArrayNotHasKey('parent_name', $row);
        self::assertSame('', $row['name']);
        self::assertNull($row['unit_price']);
        self::assertStringContainsString('No eligible price', $row['error']);
    }

    public static function variantParents(): iterable
    {
        yield 'unavailable parent' => [null];
        yield 'available parent without a linked choice' => [90];
    }

    public function testBatchesLookupAndDiscardsAllTargetsWhenAnySkuIsRestrictedOrNativeWins(): void
    {
        $options = [
            'ids' => ['A' => 5, 'B' => 6, 'C' => 7, 'case' => 8],
            'products' => [
                5 => ['sku' => 'A', 'name' => 'Alpha', 'native' => 100.0],
                7 => ['sku' => 'C', 'name' => 'Native winner', 'native' => 9.0],
                8 => ['sku' => 'CASE', 'name' => 'Wrong case', 'native' => 100.0],
            ],
            'prices' => [
                5 => [$this->fixed(21, '10')],
                6 => [$this->fixed(22, '10')],
                7 => [$this->fixed(23, '10')],
                8 => [$this->fixed(24, '10')],
            ],
            'stock_args' => [[5, 1.0, 1.0, 0.0, 1]],
        ];
        $lines = array_map(static fn ($sku) => ['line' => ord($sku[0]), 'sku' => $sku, 'qty' => '1'], ['A', 'B', 'C', 'case']);
        $result = $this->service($options)->build(11, $this->quote(), $lines);
        self::assertSame([], $result['targets']);
        self::assertNull($result['review']['total']);
        self::assertSame('10.0000', $result['review']['items'][0]['unit_price']);
        foreach (array_slice($result['review']['items'], 1) as $row) {
            self::assertSame('', $row['name']);
            self::assertNull($row['unit_price']);
            self::assertNotSame('', $row['error']);
        }
        self::assertStringNotContainsString('Wrong case', json_encode($result['review']));
        self::assertStringNotContainsString('Native winner', json_encode($result['review']));
    }

    #[DataProvider('collisions')]
    public function testRejectsCartCollisionsWithoutCheckingStock(array $items): void
    {
        $options = [
            'items' => $items,
            'ids' => ['A' => 5],
            'products' => [5 => ['sku' => 'A', 'name' => 'Alpha', 'native' => 100.0]],
            'prices' => [5 => [$this->fixed(21, '10')]],
            'stock_args' => [],
        ];
        $result = $this->service($options)->build(11, $this->quote($options), [
            ['line' => 1, 'sku' => 'A', 'qty' => '1'],
        ]);
        self::assertSame([], $result['targets']);
        self::assertNull($result['review']['total']);
        self::assertStringContainsString('Review this item', $result['review']['items'][0]['error']);
    }

    public static function collisions(): iterable
    {
        $base = ['id' => 31, 'product' => 5, 'qty' => '1'];
        yield 'custom price' => [[$base + ['custom' => '1.00']]];
        yield 'original custom price' => [[$base + ['original' => '1.00']]];
        yield 'child object' => [[$base + ['parent' => true]]];
        yield 'child ID' => [[$base + ['parent_id' => 99]]];
        yield 'split lines' => [[$base, ['id' => 32, 'product' => 5, 'qty' => '2']]];
    }

    public function testRejectsStockAndQuantityOverflow(): void
    {
        $options = [
            'items' => [['id' => 31, 'product' => 5, 'qty' => '99999999']],
            'ids' => ['A' => 5, 'B' => 6],
            'products' => [
                5 => ['sku' => 'A', 'name' => 'Alpha', 'native' => 100.0],
                6 => ['sku' => 'B', 'name' => 'Beta', 'native' => 100.0],
            ],
            'prices' => [5 => [$this->fixed(21, '10')], 6 => [$this->fixed(22, '10')]],
            'stock_args' => [[6, 2.0, 2.0, 0.0, 1]],
            'stock_error' => true,
        ];
        $result = $this->service($options)->build(11, $this->quote($options), [
            ['line' => 1, 'sku' => 'A', 'qty' => '1'],
            ['line' => 2, 'sku' => 'B', 'qty' => '2'],
        ]);
        self::assertSame([], $result['targets']);
        self::assertNull($result['review']['total']);
        self::assertStringContainsString('Reduce the quantity', $result['review']['items'][0]['error']);
        self::assertStringContainsString('unavailable', $result['review']['items'][1]['error']);
    }

    private function fixed(int $id, string $value): array
    {
        return ['agreement_id' => $id, 'min_qty' => '1', 'price_type' => 'fixed', 'price_value' => $value];
    }

    private function quote(array $options = []): Quote
    {
        $quote = $this->createStub(Quote::class);
        $quote->method('getCustomerIsGuest')->willReturn($options['guest'] ?? false);
        $quote->method('getStoreId')->willReturn($options['store'] ?? 3);
        $quote->method('getId')->willReturn(17);
        $quote->method('getIsActive')->willReturn($options['active'] ?? true);
        $quote->method('__call')->willReturnCallback(static fn ($method) => match ($method) {
            'getCustomerId' => $options['customer'] ?? 11,
            'getIsMultiShipping' => $options['multi'] ?? false,
            'getCouponCode' => 'SAVE',
            default => throw new \LogicException('Unexpected quote method ' . $method),
        });
        $items = [];
        foreach ($options['items'] ?? [] as $data) {
            if ($data instanceof Item) {
                $items[] = $data;
                continue;
            }
            $item = $this->createStub(Item::class);
            $item->method('getId')->willReturn($data['id']);
            $item->method('getQty')->willReturn($data['qty']);
            $item->method('getParentItem')->willReturn(($data['parent'] ?? false) ? $this->createStub(Item::class) : null);
            $item->method('__call')->willReturnCallback(static fn ($method) => match ($method) {
                'getProductId' => $data['product'],
                'getCustomPrice' => $data['custom'] ?? null,
                'getOriginalCustomPrice' => $data['original'] ?? null,
                'getParentItemId' => $data['parent_id'] ?? null,
                'hasCustomPrice' => isset($data['custom']),
                'hasOriginalCustomPrice' => isset($data['original']),
                default => throw new \LogicException('Unexpected item method ' . $method),
            });
            $items[] = $item;
        }
        $quote->method('getAllItems')->willReturn($items);
        return $quote;
    }

    private function service(array $options, bool $catalog = true, bool $customer = true): Preview
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(3);
        $store->method('getWebsiteId')->willReturn(1);
        $store->method('getBaseCurrencyCode')->willReturn('EUR');
        $store->method('getCurrentCurrencyCode')->willReturn('EUR');
        $store->method('getCurrentCurrencyRate')->willReturn(1.0);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);

        $buyer = $this->createStub(CustomerInterface::class);
        $buyer->method('getWebsiteId')->willReturn($options['website'] ?? 1);
        $buyer->method('getGroupId')->willReturn(8);
        $customers = $this->createMock(CustomerRepositoryInterface::class);
        $customers->expects($customer ? self::once() : self::never())->method('getById')->with(11)->willReturn($buyer);
        $sharing = $this->createStub(Share::class);
        $sharing->method('isGlobalScope')->willReturn(false);

        $products = $this->createMock(Products::class);
        $products->expects($catalog ? self::once() : self::never())->method('getProductsIdsBySkus')
            ->with(array_keys($options['ids'] ?? []))->willReturn($options['ids'] ?? []);
        $lookup = $this->createMock(AgreementLookup::class);
        $lookup->expects($catalog ? self::once() : self::never())->method('active')
            ->with($store, 11, array_values($options['ids'] ?? []))->willReturn($options['prices'] ?? []);
        $visible = [];
        foreach ($options['products'] ?? [] as $id => $data) {
            $visible[$id] = $this->product($data);
        }
        $variant = $options['variant'] ?? null;
        $variants = $this->createMock(VariantCatalog::class);
        $choices = [];
        if ($variant === null) {
            $variants->expects(self::never())->method('parent');
            $variants->expects(self::never())->method('choices');
        } else {
            $parent = $variant['parent_id'] === null ? null : $this->createStub(Product::class);
            $variants->expects(self::once())->method('parent')->with($store, 11, $variant['sku'])->willReturn($parent);
            $choiceLookup = $variants->expects($parent ? self::once() : self::never())->method('choices');
            if ($parent) {
                $parent->method('getName')->willReturn($variant['name']);
                foreach ($variant['choices'] as $id => $data) {
                    $choices[$id] = [
                        'product' => $this->product($data), 'parent_id' => $variant['parent_id'],
                        'super_attribute' => $data['attributes'],
                    ];
                }
                $choiceLookup->with($store, 11, 8, $parent, $variant['children'])->willReturn($choices);
            }
        }
        $offers = $this->createMock(CatalogOffers::class);
        $offers->expects($catalog ? self::once() : self::never())->method('visibleProducts')
            ->with($store, 11, 8, array_keys(array_diff_key($options['prices'] ?? [], $choices)), true)->willReturn($visible);

        $expected = $options['stock_args'] ?? [];
        $stock = $this->createMock(StockStateInterface::class);
        $stock->expects(self::exactly(count($expected)))->method('checkQuoteItemQty')
            ->willReturnCallback(static function (...$args) use (&$expected, $options): DataObject {
                self::assertSame(array_shift($expected), $args);
                return new DataObject(['has_error' => $options['stock_error'] ?? ($options['stock_error_at'] ?? null) === $args[1]]);
            });
        $tax = $this->createStub(TaxConfig::class);
        $tax->method('priceIncludesTax')->willReturn(true);
        return new Preview(
            $stores, $customers, $sharing, $products, $lookup, $offers, new Calculator(), $stock, $tax,
            $variants, new QuoteTarget(new Eligibility())
        );
    }

    private function product(array $data): Product
    {
        $product = $this->createStub(Product::class);
        $product->method('getSku')->willReturn($data['sku']);
        $product->method('getName')->willReturn($data['name']);
        $product->method('getPrice')->willReturn(100.0);
        $product->method('getFinalPrice')->willReturn($data['native']);
        return $product;
    }

    private function configurableCartItems(): array
    {
        $variant = (new \ReflectionClass(Product::class))->newInstanceWithoutConstructor();
        $variant->setData(['entity_id' => 5, 'type_id' => 'simple']);
        $configurable = (new \ReflectionClass(Product::class))->newInstanceWithoutConstructor();
        $configurable->setData(['entity_id' => 90, 'type_id' => 'configurable']);
        $parent = (new \ReflectionClass(Item::class))->newInstanceWithoutConstructor();
        $parent->setData(['product_id' => 90, 'product' => $configurable, 'qty' => '6'])->setId(31);
        $child = (new \ReflectionClass(Item::class))->newInstanceWithoutConstructor();
        $child->setData(['product_id' => 5, 'product' => $variant, 'qty' => '1'])->setId(32)->setParentItem($parent);
        $selection = (new \ReflectionClass(Option::class))->newInstanceWithoutConstructor();
        $parent->addOption($selection->setData(['code' => 'simple_product', 'value' => '5']));
        return [$parent, $child];
    }
}
