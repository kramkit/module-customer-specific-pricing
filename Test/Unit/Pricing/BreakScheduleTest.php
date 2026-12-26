<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Pricing;

use KramKit\CustomerSpecificPricing\Model\Pricing\BreakSchedule;
use PHPUnit\Framework\TestCase;

final class BreakScheduleTest extends TestCase
{
    public function testMergeUsesTheLowestAvailablePriceAtEachWholeQuantity(): void
    {
        $variant = [
            'id' => 42,
            'price' => 20.0,
            'tiers' => [['qty' => 10, 'price' => 12], ['qty' => 4, 'price' => 17]],
        ];
        $offers = [
            ['qty' => 5.0001, 'price' => 14],
            ['qty' => 1, 'price' => 16],
            ['qty' => 6, 'price' => 15],
            ['qty' => 10, 'price' => 13],
            ['qty' => 20, 'price' => 12],
        ];
        self::assertSame([
            'id' => 42,
            'price' => 16.0,
            'tiers' => [['qty' => 6, 'price' => 14.0], ['qty' => 10, 'price' => 12.0]],
        ], (new BreakSchedule())->merge($variant, $offers));
    }

    public function testHiddenOrUnmatchedRowsAreUntouched(): void
    {
        $schedule = new BreakSchedule();
        $hidden = ['price' => null, 'tiers' => []];
        self::assertSame($hidden, $schedule->merge($hidden, [['qty' => 1, 'price' => 13]]));
        $ordinary = ['price' => 20, 'tiers' => [['qty' => 5, 'price' => 18]]];
        self::assertSame($ordinary, $schedule->merge($ordinary, []));
    }
}
