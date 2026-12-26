<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\PriceBook;

use KramKit\CustomerSpecificPricing\Model\PriceBook\Csv;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CsvTest extends TestCase
{
    public function testPreservesUtf8DecimalsNullableCurrentAndHigherTiersWithoutInternalData(): void
    {
        $page = $this->page('SKU-Ä', "Café, \"large\"\nsize");
        $page['items'][0]['agreement_id'] = 345;
        $page['items'][0]['customer_email'] = 'private@example.invalid';
        $page['items'][0]['product'] = new \stdClass();
        $csv = (new Csv())->render($page);
        $rows = $this->rows($csv);
        self::assertSame(['sku', 'name', 'kind', 'quantity', 'unit_price', 'currency', 'includes_tax', 'ends_at'], $rows[0]);
        self::assertSame(['SKU-Ä', "Café, \"large\"\nsize", 'current', '1.0001', '', 'EUR', '1', ''], $rows[1]);
        self::assertSame(['SKU-Ä', "Café, \"large\"\nsize", 'tier', '10.0001', '12.5000', 'EUR', '1', ''], $rows[2]);
        self::assertStringNotContainsString('private@example.invalid', $csv);
        self::assertStringNotContainsString('agreement', $csv);
        self::assertStringNotContainsString('345', $csv);
        self::assertStringContainsString("\r\n", $csv);
    }

    public function testWritesCurrentAmountAndItsExpiryOnlyOnCurrentRow(): void
    {
        $page = $this->page('A', 'Item');
        $page['items'][0]['unit_price'] = 0.0;
        $page['items'][0]['ends_at'] = '2026-12-31 23:59:59';
        $page['includes_tax'] = false;
        $rows = $this->rows((new Csv())->render($page));
        self::assertSame('0.0000', $rows[1][4]);
        self::assertSame('0', $rows[1][6]);
        self::assertSame('2026-12-31 23:59:59', $rows[1][7]);
        self::assertSame('', $rows[2][7]);
    }

    #[DataProvider('formulaFields')]
    public function testNeutralizesSpreadsheetFormulaPrefixes(string $value): void
    {
        $rows = $this->rows((new Csv())->render($this->page($value, $value)));
        self::assertSame("'" . $value, $rows[1][0]);
        self::assertSame("'" . $value, $rows[1][1]);
        self::assertSame("'" . $value, $rows[2][0]);
    }

    public static function formulaFields(): array
    {
        return array_map(static fn (string $value): array => [$value], [
            '=SUM(1,2)', '+1', '-1', '@SUM(1)', '   =1', "\t=1", "\r=1", "\n=1", " \t+1",
            "\u{00a0}=1", "\u{2003}@SUM(1)", "\u{feff}=1", "\tplain text",
        ]);
    }

    public function testEmptyPageStillHasTheColumnHeader(): void
    {
        $page = $this->page('A', 'Item');
        $page['items'] = [];
        self::assertCount(1, $this->rows((new Csv())->render($page)));
    }

    private function page(string $sku, string $name): array
    {
        return [
            'items' => [[
                'sku' => $sku, 'name' => $name, 'quantity' => '1.0001', 'unit_price' => null,
                'breaks' => [['quantity' => '10.0001', 'unit_price' => 12.5]], 'ends_at' => null,
            ]],
            'currency' => 'EUR', 'includes_tax' => true,
        ];
    }

    private function rows(string $csv): array
    {
        $stream = fopen('php://memory', 'w+');
        try {
            fwrite($stream, $csv);
            rewind($stream);
            $rows = [];
            while (($row = fgetcsv($stream, 0, ',', '"', '')) !== false) {
                $rows[] = $row;
            }
            return $rows;
        } finally {
            fclose($stream);
        }
    }
}
