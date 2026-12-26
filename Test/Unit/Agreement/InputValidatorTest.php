<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Agreement;

use KramKit\CustomerSpecificPricing\Model\Agreement\InputValidator;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InputValidatorTest extends TestCase
{
    private const AGREEMENT = [
        'website_id' => '2',
        'customer_id' => 17,
        'sku' => 'Bügel-東京',
        'currency_code' => 'EUR',
        'price_type' => 'fixed',
        'price_value' => '0.0001'
    ];

    public function testNormalizesDefaultsAndPreservesExactText(): void
    {
        $reference = str_repeat('é', 64);
        $input = self::AGREEMENT + ['reference' => $reference, 'starts_at' => '', 'created_by' => 999];

        self::assertSame([
            'website_id' => 2,
            'customer_id' => 17,
            'sku' => 'Bügel-東京',
            'currency_code' => 'EUR',
            'min_qty' => '1.0000',
            'price_type' => 'fixed',
            'price_value' => '0.0001',
            'starts_at' => null,
            'ends_at' => null,
            'reference' => $reference
        ], (new InputValidator())->validate($input));
    }

    public function testAcceptsDecimalLimitsAndUtcIntervals(): void
    {
        $input = array_replace(self::AGREEMENT, [
            'min_qty' => '99999999.9999',
            'price_type' => 'percent',
            'price_value' => '99.9999',
            'starts_at' => '2040-02-29 23:59:59',
            'ends_at' => '2040-03-01 00:00:00'
        ]);
        $validated = (new InputValidator())->validate($input);

        self::assertSame('99999999.9999', $validated['min_qty']);
        self::assertSame('99.9999', $validated['price_value']);
        self::assertSame($input['starts_at'], $validated['starts_at']);
        self::assertSame($input['ends_at'], $validated['ends_at']);
    }

    #[DataProvider('invalidFields')]
    public function testRejectsInvalidFields(array $fields): void
    {
        $this->expectException(LocalizedException::class);
        (new InputValidator())->validate(array_replace(self::AGREEMENT, $fields));
    }

    public static function invalidFields(): iterable
    {
        yield 'Admin website' => [['website_id' => 0]];
        yield 'Website ID overflow' => [['website_id' => '65536']];
        yield 'Customer ID overflow' => [['customer_id' => '4294967296']];
        yield 'Empty SKU' => [['sku' => '']];
        yield 'Long SKU' => [['sku' => str_repeat('é', 65)]];
        yield 'Invalid text encoding' => [['reference' => "\xFF"]];
        yield 'Long reference' => [['reference' => str_repeat('é', 65)]];
        yield 'Invalid currency' => [['currency_code' => 'eur']];
        yield 'Invalid type' => [['price_type' => 'absolute']];
        yield 'Zero quantity' => [['min_qty' => '0.0000']];
        yield 'Quantity precision overflow' => [['min_qty' => '0.00001']];
        yield 'Price overflow' => [['price_value' => '100000000.0000']];
        yield 'Float price' => [['price_value' => 39.99]];
        yield 'Exponent price' => [['price_value' => '1e2']];
        yield 'Zero fixed price' => [['price_value' => '0.0000']];
        yield '100 percent discount' => [['price_type' => 'percent', 'price_value' => '100.0000']];
        yield 'Invalid leap day' => [['starts_at' => '2026-02-29 12:00:00']];
        yield 'Invalid time format' => [['starts_at' => '2026-01-01T12:00:00Z']];
        yield 'Invalid UTC hour' => [['ends_at' => '2026-01-01 24:00:00']];
        yield 'Timestamp below storage range' => [['starts_at' => '0999-12-31 23:59:59']];
        yield 'Empty interval' => [['starts_at' => '2026-01-01 00:00:00', 'ends_at' => '2026-01-01 00:00:00']];
    }
}
