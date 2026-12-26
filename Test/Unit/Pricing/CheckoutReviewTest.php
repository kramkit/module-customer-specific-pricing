<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Pricing;

use KramKit\CustomerSpecificPricing\Model\Config;
use KramKit\CustomerSpecificPricing\Model\Pricing\AgreementLookup;
use KramKit\CustomerSpecificPricing\Model\Pricing\QuoteTarget;
use KramKit\CustomerSpecificPricing\Plugin\CheckoutReview;
use Magento\Catalog\Model\Product;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Magento\Quote\Model\QuoteManagement;
use Magento\Store\Model\Store;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CheckoutReviewTest extends TestCase
{
    #[DataProvider('coverage')]
    public function testOnlyCurrentCoverageTriggersTheExistingTotalsReview(bool $covered): void
    {
        [$quote, $item, $store] = $this->quote();
        $lookup = $this->createMock(AgreementLookup::class);
        $lookup->expects(self::once())->method('hasActive')->with($store, 12, [23])->willReturn($covered);
        $lookup->expects(self::never())->method('active');
        $quote->expects($covered ? self::once() : self::never())->method('collectTotals')->willReturnCallback(
            static function () use ($quote): Quote {
                self::assertFalse($quote->getTotalsCollectedFlag());
                return $quote;
            }
        );
        $this->review($lookup, $item)->beforeSubmit($this->createStub(QuoteManagement::class), $quote);
    }

    public static function coverage(): array
    {
        return [[true], [false]];
    }

    public function testChangedTotalsStillRejectCheckoutAfterAFreshCollection(): void
    {
        [$quote, $item, $store] = $this->quote();
        $lookup = $this->createMock(AgreementLookup::class);
        $lookup->expects(self::once())->method('hasActive')->with($store, 12, [23])->willReturn(true);
        $lookup->expects(self::never())->method('active');
        $quote->expects(self::once())->method('collectTotals')->willReturnCallback(
            static fn (): Quote => $quote->setGrandTotal(9)->setBaseGrandTotal(9)
        );
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Your prices have changed. Return to the cart and review the new totals before placing the order.');
        $this->review($lookup, $item)->beforeSubmit($this->createStub(QuoteManagement::class), $quote);
    }

    public function testExistingAgreementAlwaysRecollectsWithoutAnExistenceProbe(): void
    {
        [$quote, $item] = $this->quote();
        $item->setData('kramkit_price_id', 45);
        $lookup = $this->createMock(AgreementLookup::class);
        $lookup->expects(self::never())->method('hasActive');
        $lookup->expects(self::never())->method('active');
        $quote->expects(self::once())->method('collectTotals')->willReturnSelf();
        $target = $this->createMock(QuoteTarget::class);
        $target->expects(self::never())->method('product');
        $config = $this->createStub(Config::class);
        $config->method('isEnabled')->willReturn(false);
        (new CheckoutReview($config, $lookup, $target))->beforeSubmit(
            $this->createStub(QuoteManagement::class),
            $quote
        );
    }

    public function testGuestDoesNotProbeBuyerCoverage(): void
    {
        [$quote] = $this->quote();
        $quote->setCustomerIsGuest(true);
        $quote->expects(self::never())->method('collectTotals');
        $lookup = $this->createMock(AgreementLookup::class);
        $lookup->expects(self::never())->method('hasActive');
        $lookup->expects(self::never())->method('active');
        $target = $this->createMock(QuoteTarget::class);
        $target->expects(self::never())->method('product');
        (new CheckoutReview($this->createStub(Config::class), $lookup, $target))->beforeSubmit(
            $this->createStub(QuoteManagement::class),
            $quote
        );
    }

    private function review(AgreementLookup $lookup, Item $item): CheckoutReview
    {
        $config = $this->createStub(Config::class);
        $config->method('isEnabled')->willReturn(true);
        $product = (new \ReflectionClass(Product::class))->newInstanceWithoutConstructor();
        $product->setData('entity_id', 23);
        $target = $this->createMock(QuoteTarget::class);
        $target->expects(self::once())->method('product')->with($item)->willReturn($product);
        return new CheckoutReview($config, $lookup, $target);
    }

    private function quote(): array
    {
        $item = (new \ReflectionClass(Item::class))->newInstanceWithoutConstructor();
        $item->setData(['product_id' => 23, 'base_row_total' => 10]);
        $store = $this->createStub(Store::class);
        $quote = $this->getMockBuilder(Quote::class)->disableOriginalConstructor()
            ->onlyMethods(['getAllVisibleItems', 'getStore', 'collectTotals'])->getMock();
        $quote->setData([
            'customer_id' => 12, 'customer_is_guest' => false, 'store_id' => 2,
            'grand_total' => 10, 'base_grand_total' => 10, 'totals_collected_flag' => true,
        ]);
        $quote->method('getAllVisibleItems')->willReturn([$item]);
        $quote->method('getStore')->willReturn($store);
        return [$quote, $item, $store];
    }
}
