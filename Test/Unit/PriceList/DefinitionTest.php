<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\PriceList;

use KramKit\CustomerSpecificPricing\Model\Agreement\InputValidator;
use KramKit\CustomerSpecificPricing\Model\PriceList\Definition;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DefinitionTest extends TestCase
{
    private const HEADER = 'sku,min_qty,price_type,price_value,starts_at,ends_at,reference';

    private function input(string $csv): array
    {
        return [
            'website_id' => '2', 'code' => 'retail_1', 'name' => '  Café 東京  ',
            'currency_code' => 'EUR', 'previous_id' => '0', 'customer_ids' => ['20', 3], 'csv' => $csv
        ];
    }

    public function testNormalizesRowsAndAdjacentPeriods(): void
    {
        $csv = "\xEF\xBB\xBF" . self::HEADER . "\r\n"
            . '" PART,東京 ",,fixed,12.25,,2026-01-01 00:00:00, First ' . "\r\n"
            . '" PART,東京 ",1.0000,percent,5,2026-01-01 00:00:00,,' . "\r\n";
        $result = (new Definition(new InputValidator()))->normalize($this->input($csv));
        self::assertSame(2, $result['website_id']);
        self::assertSame('Café 東京', $result['name']);
        self::assertSame(0, $result['previous_id']);
        self::assertSame([3, 20], $result['customer_ids']);
        self::assertArrayNotHasKey('csv', $result);
        self::assertSame([
            'sku' => ' PART,東京 ', 'min_qty' => '1.0000', 'price_type' => 'fixed',
            'price_value' => '12.2500', 'starts_at' => null, 'ends_at' => '2026-01-01 00:00:00',
            'reference' => 'First'
        ], $result['rows'][0]);
        self::assertNull($result['rows'][1]['reference']);
    }

    #[DataProvider('invalidCsv')]
    public function testRejectsInvalidCsv(string $csv, string $message): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage($message);
        (new Definition(new InputValidator()))->normalize($this->input($csv));
    }

    public static function invalidCsv(): iterable
    {
        $header = self::HEADER . "\n";
        yield 'header' => ['sku,price_type' . "\n", 'Row 1'];
        yield 'no data' => [$header, 'between 1 and 1000'];
        yield 'too many rows' => [$header . str_repeat("SKU,1,fixed,2,,,\n", 1001), 'between 1 and 1000'];
        yield 'too many bytes' => [str_repeat('x', 1048577), '1 MiB'];
        yield 'invalid utf8' => [$header . "SKU,1,fixed,2,,,\xFF", 'UTF-8'];
        yield 'blank line' => [$header . "\nSKU,1,fixed,2,,,", 'Row 2'];
        yield 'multiline' => [$header . 'SKU,1,fixed,2,,,"one' . "\n" . 'two"', 'Row 2'];
        yield 'control' => [$header . "SKU,1,fixed,2,,,a\tb", 'Row 2'];
        yield 'bad quoting' => [$header . 'SKU,1,fixed,2,,,a"b', 'Row 2'];
        yield 'missing field' => [$header . 'SKU,1,fixed,2,,', 'Row 2'];
        yield 'formula sku' => [$header . ' =SUM(1),1,fixed,2,,,', 'Row 2'];
        yield 'formula reference' => [$header . 'SKU,1,fixed,2,,, @test', 'Row 2'];
        yield 'invalid amount' => [$header . 'SKU,1,fixed,0,,,', 'Row 2'];
        yield 'overlap' => [$header . "SKU,1,fixed,2,,2026-02-01 00:00:00,\n"
            . 'SKU,1.0000,fixed,3,2026-01-01 00:00:00,,', 'Rows 2 and 3'];
    }

    #[DataProvider('invalidFields')]
    public function testRejectsInvalidDefinition(array $fields): void
    {
        $input = $this->input(self::HEADER . "\nSKU,1,fixed,2,,,");
        $this->expectException(LocalizedException::class);
        (new Definition(new InputValidator()))->normalize(array_replace($input, $fields));
    }

    public static function invalidFields(): iterable
    {
        yield [['website_id' => 0]];
        yield [['code' => 'Uppercase']];
        yield [['code' => str_repeat('a', 33)]];
        yield [['name' => str_repeat('é', 81)]];
        yield [['currency_code' => 'eur']];
        yield [['previous_id' => -1]];
        yield [['customer_ids' => []]];
        yield [['customer_ids' => [1, '1']]];
        yield [['customer_ids' => range(1, 501)]];
    }
}
