<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\PriceBook;

use KramKit\CustomerSpecificPricing\Model\PriceBook\Schedule;
use KramKit\CustomerSpecificPricing\Model\Pricing\Calculator;
use Magento\Catalog\Model\Product;
use PHPUnit\Framework\TestCase;

final class ScheduleTest extends TestCase
{
    private function product(): Product
    {
        $product = $this->createStub(Product::class);
        $product->method('getName')->willReturn('Crème');
        $product->method('getSku')->willReturn('ACME-A');
        $product->method('getPrice')->willReturn(100.0);
        $product->method('getFinalPrice')->willReturnCallback(
            static fn (float $qty): float => $qty >= 20 ? 45.0 : ($qty >= 10 ? 65.0 : 90.0)
        );
        return $product;
    }

    private function row(int $id, string $minimum, string $value, string $type = 'fixed'): array
    {
        return [
            'agreement_id' => $id, 'min_qty' => $minimum, 'price_type' => $type, 'price_value' => $value,
            'ends_at' => '2032-01-0' . $id . ' 00:00:00', 'reference' => 'Internal note',
        ];
    }

    public function testOnlyImprovingBreaksSurviveQuantitySpecificNativePricing(): void
    {
        $product = $this->product();
        $item = (new Schedule(new Calculator()))->item($product, '1', [
            $this->row(9, '20.0000', '55'),
            $this->row(8, '15.0000', '40', 'percent'),
            $this->row(7, '10.0000', '65'),
            $this->row(6, '8.5000', '76'),
            $this->row(5, '5.2500', '22', 'percent'),
            $this->row(4, '5.2500', '75'),
            $this->row(3, '1.0000', '80'),
            $this->row(2, '1.0000', '80'),
        ], 1.0);
        self::assertSame(80.0, $item['unit_price']);
        self::assertSame('2032-01-03 00:00:00', $item['ends_at']);
        self::assertSame([
            ['quantity' => '5.25', 'unit_price' => 75.0],
            ['quantity' => '15', 'unit_price' => 60.0],
        ], $item['breaks']);
        self::assertSame('Crème', $item['name']);
        self::assertSame($product, $item['product']);
        self::assertArrayNotHasKey('reference', $item);
        self::assertArrayNotHasKey('agreement_id', $item);
    }

    public function testNativeTieIsHiddenButBetterVolumePriceRemainsDiscoverable(): void
    {
        $terms = [$this->row(2, '5', '64'), $this->row(1, '1', '90')];
        $schedule = new Schedule(new Calculator());
        $item = $schedule->item($this->product(), '1', $terms, 1.0);
        self::assertNull($item['unit_price']);
        self::assertNull($item['ends_at']);
        self::assertSame([['quantity' => '5', 'unit_price' => 64.0]], $item['breaks']);
        $item = $schedule->item($this->product(), '5', $terms, 1.0);
        self::assertSame(64.0, $item['unit_price']);
        self::assertSame([], $item['breaks']);
        self::assertNull($schedule->item($this->product(), '20', $terms, 1.0));
    }

    public function testUnchargeableConvertedPricesAreExcluded(): void
    {
        $terms = [$this->row(2, '10', '0.01'), $this->row(1, '1', '0.02')];
        self::assertNull((new Schedule(new Calculator()))->item($this->product(), '1', $terms, 0.1));
    }

    public function testDecimalNormalizationPreservesSignificantZeros(): void
    {
        foreach (['0010.0000' => '10', '0.0001' => '0.0001', '99999999.9999' => '99999999.9999'] as $raw => $value) {
            self::assertSame($value, Schedule::quantity($raw));
        }
    }
}
