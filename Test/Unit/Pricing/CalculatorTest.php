<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Pricing;

use KramKit\CustomerSpecificPricing\Model\Pricing\Calculator;
use KramKit\CustomerSpecificPricing\Model\Pricing\Decision;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CalculatorTest extends TestCase
{
    private const BREAKS = [
        ['agreement_id' => 12, 'min_qty' => '5.5000', 'price_type' => 'percent', 'price_value' => '30.0000'],
        ['agreement_id' => 10, 'min_qty' => '1.0000', 'price_type' => 'fixed', 'price_value' => '24.0000'],
    ];

    #[DataProvider('scenarios')]
    public function testPicksLowestEligibleUnitAmount(float $qty, float $native, float $price, ?int $winner): void
    {
        $result = $this->decideWithWinnerParity(30.0, $native, $qty, self::BREAKS);
        self::assertSame($price, $result->price);
        self::assertSame($winner, $result->agreementId);
        if ($winner) {
            self::assertSame('selected', $result->candidates[$winner]['status']);
        }
    }

    public static function scenarios(): array
    {
        return [
            'below all breaks' => [0.9999, 30.0, 30.0, null],
            'quantity one' => [1.0, 30.0, 24.0, 10],
            'just below second threshold' => [5.4999, 30.0, 24.0, 10],
            'quantity rounding reaches the threshold' => [5.49996, 30.0, 21.0, 12],
            'inclusive second threshold' => [5.5, 30.0, 21.0, 12],
            'percentage uses regular amount' => [6.0, 23.0, 21.0, 12],
            'native special wins' => [6.0, 19.0, 19.0, null],
            'native wins ties' => [6.0, 21.0, 21.0, null],
            'zero native amount' => [6.0, 0.0, 0.0, null],
        ];
    }

    public function testProvidesReasonsAndKeepsHigherThresholdForEqualDiscounts(): void
    {
        $result = $this->decideWithWinnerParity(30, 30, 3, self::BREAKS);
        self::assertSame(['status' => 'below_minimum', 'min_qty' => '5.5000'], $result->candidates[12]);
        $breaks = self::BREAKS;
        $breaks[1]['price_value'] = '21.0000';
        $result = $this->decideWithWinnerParity(30, 30, 6, $breaks);
        self::assertSame(12, $result->agreementId);
        self::assertSame(['status' => 'eligible', 'amount' => '21.0000'], $result->candidates[10]);
        $breaks[1]['price_value'] = '20.0000';
        self::assertSame(10, $this->decideWithWinnerParity(30, 30, 6, $breaks)->agreementId);
    }

    public function testRoundsPositiveHalfUpOnceAtFourDecimals(): void
    {
        $breaks = self::BREAKS;
        $breaks[0]['price_value'] = '12.5000';
        $result = $this->decideWithWinnerParity(10.0004, 10, 6, $breaks);
        self::assertSame(8.7504, $result->price);
        self::assertSame(['status' => 'selected', 'amount' => '8.7504'], $result->candidates[12]);
    }

    public function testSkipsAmountsThatWouldRoundToAFreeItem(): void
    {
        $breaks = self::BREAKS;
        $breaks[0]['price_value'] = '99.9999';
        $breaks[1]['price_value'] = '0.0100';
        $result = $this->decideWithWinnerParity(30, 30, 6, $breaks, 0.2);
        self::assertNull($result->agreementId);
        self::assertSame(30.0, $result->price);
        self::assertSame('invalid', $result->candidates[12]['status']);
        self::assertSame('invalid', $result->candidates[10]['status']);
    }

    public function testFixedAmountsKeepTheirPrecisionAtTheMinorUnitBoundary(): void
    {
        $breaks = [
            ['agreement_id' => 12, 'min_qty' => '1.0000', 'price_type' => 'fixed', 'price_value' => '0.0049'],
            ['agreement_id' => 11, 'min_qty' => '1.0000', 'price_type' => 'unknown', 'price_value' => '0.0100'],
            ['agreement_id' => 10, 'min_qty' => '1.0000', 'price_type' => 'fixed', 'price_value' => '0.0100'],
        ];
        $result = $this->decideWithWinnerParity(30, 30, 1, $breaks, 0.5);
        self::assertSame(0.01, $result->price);
        self::assertSame(10, $result->agreementId);
        self::assertSame([
            12 => ['status' => 'invalid', 'amount' => '0.0049'],
            11 => ['status' => 'invalid', 'amount' => '0'],
            10 => ['status' => 'selected', 'amount' => '0.0100'],
        ], $result->candidates);
    }

    public function testZeroRegularPriceStillAllowsFixedPrices(): void
    {
        $result = $this->decideWithWinnerParity(0, 30, 6, self::BREAKS);
        self::assertSame(24.0, $result->price);
        self::assertSame(10, $result->agreementId);
        self::assertSame(['status' => 'invalid', 'amount' => '0.0000'], $result->candidates[12]);
    }

    public function testEmptyBreaksKeepNativePrice(): void
    {
        $result = $this->decideWithWinnerParity(30, 24.1234, 1, []);
        self::assertSame(24.1234, $result->price);
        self::assertNull($result->agreementId);
        self::assertSame([], $result->candidates);
    }

    private function decideWithWinnerParity(
        float $regular,
        float $native,
        float $quantity,
        array $breaks,
        float $currencyRate = 1.0
    ): Decision {
        $calculator = new Calculator();
        $decision = $calculator->decide($regular, $native, $quantity, $breaks, $currencyRate);
        $winner = $calculator->winner($regular, $native, $quantity, $breaks, $currencyRate);
        self::assertSame($decision->price, $winner->price);
        self::assertSame($decision->agreementId, $winner->agreementId);
        self::assertSame([], $winner->candidates);
        return $decision;
    }
}
