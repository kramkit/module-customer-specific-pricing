<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Import;

use KramKit\CustomerSpecificPricing\Model\Import\CsvReader;
use KramKit\CustomerSpecificPricing\Model\Import\ImportException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CsvReaderTest extends TestCase
{
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function testReadsBomAndQuotedFieldsAndNormalizesOptionalValues(): void
    {
        $rows = (new CsvReader())->read($this->file("\xEF\xBB\xBF" . $this->header()
            . "\r\n 1 , 12 ,\" PART,東京 \", USD ,,fixed, 10.2500 ,,, Reference \r\n"));
        self::assertSame([[
            'row' => 2,
            'input' => [
                'website_id' => '1', 'customer_id' => '12', 'sku' => ' PART,東京 ',
                'currency_code' => 'USD', 'min_qty' => '1', 'price_type' => 'fixed',
                'price_value' => '10.2500', 'starts_at' => null, 'ends_at' => null, 'reference' => 'Reference'
            ]
        ]], $rows);
    }

    #[DataProvider('invalidFiles')]
    public function testRejectsMalformedFiles(string $contents, string $reason): void
    {
        $this->expectException(ImportException::class);
        $this->expectExceptionMessage($reason);
        (new CsvReader())->read($this->file($contents));
    }

    public static function invalidFiles(): iterable
    {
        $header = implode(',', CsvReader::HEADERS);
        yield 'empty' => ['', 'Row 1'];
        yield 'unknown header' => [str_replace('sku', 'product_id', $header) . "\n", 'Row 1'];
        yield 'header whitespace' => [' ' . $header . "\n", 'Row 1'];
        yield 'no data' => [$header . "\n", 'between 1 and 10000'];
        yield 'extra column' => [$header . "\n1,12,SKU,USD,1,fixed,10,,,,extra", 'Row 2'];
        yield 'missing column' => [$header . "\n1,12,SKU,USD,1,fixed,10,,", 'Row 2'];
        yield 'blank interior row' => [$header . "\n\n1,12,SKU,USD,1,fixed,10,,,", 'Row 2'];
        yield 'open quote' => [$header . "\n1,12,SKU,USD,1,fixed,10,,,\"unfinished", 'Row 2'];
        yield 'unquoted quote' => [$header . "\n1,12,SKU,USD,1,fixed,10,,,a\"b", 'Row 2'];
        yield 'newline in field' => [$header . "\n1,12,SKU,USD,1,fixed,10,,,\"first\nsecond\"", 'Row 2'];
        yield 'control character' => [$header . "\n1,12,SKU,USD,1,fixed,10,,,\x1b[31m", 'Row 2'];
        yield 'invalid UTF-8' => [$header . "\n1,12,\xFF,USD,1,fixed,10,,,", 'valid UTF-8'];
        yield 'too many rows' => [$header . str_repeat("\n1,12,SKU,USD,1,fixed,10,,,", CsvReader::MAX_ROWS + 1), '10000'];
        yield 'too many bytes' => [str_repeat('x', CsvReader::MAX_BYTES + 1), '5 MiB'];
    }

    #[DataProvider('remotePaths')]
    public function testRejectsUrlsAndWrappers(string $path): void
    {
        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('local regular CSV');
        (new CsvReader())->read($path);
    }

    public static function remotePaths(): iterable
    {
        yield ['https://example.invalid/prices.csv'];
        yield ['file:///tmp/prices.csv'];
        yield ['php://memory'];
        yield ["bad\0path"];
    }

    public function testAcceptsExactlyTheMaximumRows(): void
    {
        $rows = (new CsvReader())->read($this->file($this->header()
            . str_repeat("\n1,12,SKU,USD,1,fixed,10,,,", CsvReader::MAX_ROWS)));
        self::assertCount(CsvReader::MAX_ROWS, $rows);
        self::assertSame(10001, $rows[9999]['row']);
    }

    private function header(): string
    {
        return implode(',', CsvReader::HEADERS);
    }

    private function file(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'pricing-');
        self::assertNotFalse($path);
        $this->paths[] = $path;
        file_put_contents($path, $contents);
        return $path;
    }
}
