<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Pricing;

use KramKit\CustomerSpecificPricing\Model\Config;
use KramKit\CustomerSpecificPricing\Model\Pricing\AgreementLookup;
use KramKit\CustomerSpecificPricing\Model\Pricing\Calculator;
use KramKit\CustomerSpecificPricing\Model\Pricing\Eligibility;
use KramKit\CustomerSpecificPricing\Model\Pricing\QuoteTarget;
use KramKit\CustomerSpecificPricing\Plugin\QuotePricing;
use Magento\Catalog\Model\Product;
use Magento\Quote\Api\Data\ShippingAssignmentInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address\Total;
use Magento\Quote\Model\Quote\Address\Total\Subtotal;
use Magento\Quote\Model\Quote\Item;
use Magento\Store\Model\Store;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class QuoteBatchTest extends TestCase
{
    public function testOneLookupUsesTheEligibleMaximumWhileEachLineKeepsItsOwnThreshold(): void
    {
        [$quote, $store] = $this->quote();
        $low = $this->item($quote, 23, 2);
        $high = $this->item($quote, 24, 5.49996);
        $override = $this->item($quote, 25, 100)->setData('custom_price', 7);
        $deleted = $this->item($quote, 26, 1000);
        $deleted->isDeleted(true);
        $lookup = $this->createMock(AgreementLookup::class);
        $lookup->expects(self::once())->method('active')->with($store, 12, [23, 24], null, 5.49996)
            ->willReturn([
                23 => [$this->row(2, '5.0000', '8.0000'), $this->row(1, '1.0000', '12.0000')],
                24 => [$this->row(3, '5.5000', '9.0000')],
            ]);
        $plugin = $this->plugin($lookup);
        $this->collect($plugin, $quote, [$low, $high, $override, $deleted], static function () use (
            $plugin,
            $low,
            $high,
            $override,
            $deleted
        ): void {
            foreach ([$low, $high, $override, $deleted] as $item) {
                $plugin->beforeCalcRowTotal($item);
            }
        });
        self::assertSame(12.0, $low->getPrice());
        self::assertSame(1, $low->getData('kramkit_price_id'));
        self::assertSame(9.0, $high->getPrice());
        self::assertSame(3, $high->getData('kramkit_price_id'));
        self::assertSame(20.0, $override->getPrice());
        self::assertNull($override->getData('kramkit_price_id'));
        self::assertSame(20.0, $deleted->getPrice());
        self::assertNull($deleted->getData('kramkit_price_id'));
    }

    #[DataProvider('initialCoverage')]
    public function testQuantityGrowthAboveTheBatchBoundRereadsEvenWhenTheBatchWasEmpty(bool $initialEmpty): void
    {
        [$quote, $store] = $this->quote();
        $item = $this->item($quote, 23, 1);
        $lookup = $this->createMock(AgreementLookup::class);
        $calls = 0;
        $lookup->expects(self::exactly(2))->method('active')->willReturnCallback(
            function (Store $scope, int $buyer, array $products, ?int $at, ?float $maxQty) use (
                $store,
                $initialEmpty,
                &$calls
            ): array {
                ++$calls;
                self::assertSame($store, $scope);
                self::assertSame(12, $buyer);
                self::assertSame([23], $products);
                self::assertNull($at);
                self::assertSame($calls === 1 ? 1.0 : 6.0, $maxQty);
                if ($calls === 1) {
                    return $initialEmpty ? [] : [23 => [$this->row(1, '1.0000', '12.0000')]];
                }
                return [23 => [$this->row(2, '5.0000', '8.0000'), $this->row(1, '1.0000', '12.0000')]];
            }
        );
        $plugin = $this->plugin($lookup);
        $this->collect($plugin, $quote, [$item], static function () use ($item, $plugin): void {
            $item->setData('qty', 6)->setPrice(20.0);
            $plugin->beforeCalcRowTotal($item);
        });
        self::assertSame(8.0, $item->getPrice());
        self::assertSame(2, $item->getData('kramkit_price_id'));
    }

    public static function initialCoverage(): array
    {
        return ['existing low break' => [false], 'initial batch empty' => [true]];
    }

    public function testQuantityGrowthWithinTheSharedBoundNeedsNoAdditionalLookup(): void
    {
        [$quote, $store] = $this->quote();
        $low = $this->item($quote, 23, 2);
        $high = $this->item($quote, 24, 10);
        $lookup = $this->createMock(AgreementLookup::class);
        $lookup->expects(self::once())->method('active')->with($store, 12, [23, 24], null, 10.0)
            ->willReturn([23 => [$this->row(2, '5.0000', '8.0000')]]);
        $plugin = $this->plugin($lookup);
        $this->collect($plugin, $quote, [$low, $high], static function () use ($low, $high, $plugin): void {
            $low->setData('qty', 6);
            $plugin->beforeCalcRowTotal($low);
            $plugin->beforeCalcRowTotal($high);
        });
        self::assertSame(8.0, $low->getPrice());
        self::assertSame(2, $low->getData('kramkit_price_id'));
        self::assertSame(20.0, $high->getPrice());
        self::assertNull($high->getData('kramkit_price_id'));
    }

    #[DataProvider('disabledContexts')]
    public function testPreviousPriceMarkerAndCachedAmountsAreRemovedForGuestOrDisabledPricing(
        bool $guest,
        bool $enabled
    ): void {
        [$quote] = $this->quote();
        $quote->setCustomerIsGuest($guest);
        $item = $this->item($quote, 23, 1);
        $item->setData('kramkit_price_id', 45);
        $cacheKeys = ['calculation_price', 'base_calculation_price', 'converted_price',
            'tax_calculation_price', 'base_tax_calculation_price'];
        foreach ($cacheKeys as $key) {
            $item->setData($key, 999);
        }
        $lookup = $this->createMock(AgreementLookup::class);
        $lookup->expects(self::never())->method('active');
        $plugin = $this->plugin($lookup, $enabled);
        $this->collect($plugin, $quote, [$item], static function () use ($item, $cacheKeys, $plugin): void {
            self::assertNull($item->getData('kramkit_price_id'));
            foreach ($cacheKeys as $key) {
                self::assertFalse($item->hasData($key), $key);
            }
            $item->setPrice(20.0);
            $plugin->beforeCalcRowTotal($item);
        });
        self::assertSame(20.0, $item->getPrice());
        self::assertNull($item->getData('kramkit_price_id'));
    }

    public static function disabledContexts(): array
    {
        return ['guest' => [true, true], 'disabled module' => [false, false]];
    }

    private function plugin(AgreementLookup $lookup, bool $enabled = true): QuotePricing
    {
        $config = $this->createStub(Config::class);
        $config->method('isEnabled')->willReturn($enabled);
        return new QuotePricing($config, $lookup, new Calculator(), new QuoteTarget(new Eligibility()));
    }

    private function collect(QuotePricing $plugin, Quote $quote, array $items, callable $during): void
    {
        $subject = $this->createStub(Subtotal::class);
        $assignment = $this->createStub(ShippingAssignmentInterface::class);
        $assignment->method('getItems')->willReturn($items);
        $result = $plugin->aroundCollect(
            $subject,
            static function () use ($subject, $during): Subtotal {
                $during();
                return $subject;
            },
            $quote,
            $assignment,
            $this->createStub(Total::class)
        );
        self::assertSame($subject, $result);
    }

    private function quote(): array
    {
        $store = $this->createStub(Store::class);
        $store->method('getCurrentCurrencyRate')->willReturn(1.0);
        $quote = $this->getMockBuilder(Quote::class)->disableOriginalConstructor()->onlyMethods(['getStore'])->getMock();
        $quote->method('getStore')->willReturn($store);
        $quote->setData(['customer_id' => 12, 'customer_is_guest' => false, 'store_id' => 2]);
        return [$quote, $store];
    }

    private function item(Quote $quote, int $productId, float $qty): Item
    {
        $product = (new \ReflectionClass(Product::class))->newInstanceWithoutConstructor();
        $product->setData(['entity_id' => $productId, 'type_id' => 'simple', 'price' => 30.0]);
        $product->setPriceCalculation(false);
        $item = (new \ReflectionClass(Item::class))->newInstanceWithoutConstructor();
        $item->setQuote($quote)->setData('product', $product)->setData('product_id', $productId)
            ->setData('qty', $qty)->setPrice(20.0);
        return $item;
    }

    private function row(int $id, string $qty, string $price): array
    {
        return ['agreement_id' => $id, 'min_qty' => $qty, 'price_type' => 'fixed', 'price_value' => $price];
    }
}
