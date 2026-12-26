<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\PriceList;

use KramKit\CustomerSpecificPricing\Model\PriceList\Changes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChangesTest extends TestCase
{
    private function row(array $overrides = []): array
    {
        return array_replace([
            'sku' => 'SKU', 'min_qty' => '1.0000', 'price_type' => 'fixed', 'price_value' => '10.0000',
            'starts_at' => null, 'ends_at' => null, 'reference' => null
        ], $overrides);
    }

    public function testIgnoresMetadataAndNormalizesDecimals(): void
    {
        $result = (new Changes())->compare(['3', '2'], [$this->row(['id' => 42])], [2, 3],
            [$this->row(['min_qty' => '01', 'price_value' => '10'])]);
        self::assertSame([
            'added_customers' => [], 'removed_customers' => [], 'added_rows' => 0, 'removed_rows' => 0,
            'changed_rows' => 0, 'higher_rows' => 0, 'details' => []
        ], $result);
    }

    #[DataProvider('riskChanges')]
    public function testClassifiesChanges(array $old, array $new, bool $risk): void
    {
        $result = (new Changes())->compare([2, 3], [$this->row($old)], [3, 4], [$this->row($new)]);
        self::assertSame([4], $result['added_customers']);
        self::assertSame([2], $result['removed_customers']);
        self::assertSame(1, $result['changed_rows']);
        self::assertSame((int) $risk, $result['higher_rows']);
        self::assertSame('changed', $result['details'][0]['kind']);
        self::assertSame($risk, $result['details'][0]['risk']);
    }

    public static function riskChanges(): iterable
    {
        yield 'higher fixed' => [[], ['price_value' => '10.0001'], true];
        yield 'lower fixed' => [[], ['price_value' => '9.9999'], false];
        yield 'lower discount' => [['price_type' => 'percent'], ['price_type' => 'percent', 'price_value' => '9'], true];
        yield 'higher discount' => [['price_type' => 'percent'], ['price_type' => 'percent', 'price_value' => '11'], false];
        yield 'changed type' => [[], ['price_type' => 'percent'], true];
        yield 'shorter' => [[], ['ends_at' => '2027-01-01 00:00:00'], true];
        yield 'longer' => [['ends_at' => '2027-01-01 00:00:00'], ['ends_at' => null, 'reference' => 'new'], false];
        yield 'reference only' => [[], ['reference' => 'new'], false];
    }

    public function testDifferentIdentityIsRemovalAndAddition(): void
    {
        $result = (new Changes())->compare([], [$this->row()], [], [$this->row(['sku' => 'sku'])]);
        self::assertSame(1, $result['removed_rows']);
        self::assertSame(1, $result['added_rows']);
        self::assertSame(1, $result['higher_rows']);
        self::assertSame('removed', $result['details'][0]['kind']);
        self::assertNull($result['details'][0]['after']);
        self::assertSame('added', $result['details'][1]['kind']);
        self::assertNull($result['details'][1]['before']);
    }
}
