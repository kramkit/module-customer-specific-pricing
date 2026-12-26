<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\QuickOrder;

use KramKit\CustomerSpecificPricing\Model\QuickOrder\Sheet;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SheetTest extends TestCase
{
    public function testCsvPreservesExactSkuAndPhysicalLineNumbers(): void
    {
        $text = "\xEF\xBB\xBF\r\nsku,quantity\r\n\" A, \"\"large\"\" \",0002.5000\r\n\r\n"
            . "東京-Ä,0.0001\r\nabc,1\r\nABC,99999999.9999\r\n";
        self::assertSame([
            ['sku' => ' A, "large" ', 'qty' => '2.5', 'line' => 3],
            ['sku' => '東京-Ä', 'qty' => '0.0001', 'line' => 5],
            ['sku' => 'abc', 'qty' => '1', 'line' => 6],
            ['sku' => 'ABC', 'qty' => '99999999.9999', 'line' => 7],
        ], (new Sheet())->parse($text));
    }

    public function testTsvAndHeaderlessSheets(): void
    {
        self::assertSame([
            ['sku' => 'part, one', 'qty' => '10', 'line' => 3],
            ['sku' => 'quoted "part"', 'qty' => '1.2', 'line' => 4],
        ], (new Sheet())->parse("\nsku\tqty\npart, one\t10.0000\n\"quoted \"\"part\"\"\"\t01.2000"));
        self::assertSame([
            ['sku' => '  A  ', 'qty' => '3', 'line' => 1],
        ], (new Sheet())->parse('  A  ,3'));
    }

    public function testAcceptsBoundaryLengthsAndNumberOfProducts(): void
    {
        $lines = [str_repeat('é', 64) . ',1'];
        for ($i = 2; $i <= Sheet::MAX_LINES; $i++) {
            $lines[] = 'SKU-' . $i . ',1';
        }
        $items = (new Sheet())->parse(implode("\n", $lines));
        self::assertCount(50, $items);
        self::assertSame(str_repeat('é', 64), $items[0]['sku']);
        self::assertSame(50, $items[49]['line']);
        self::assertCount(1, (new Sheet())->parse('A,1' . str_repeat("\n", Sheet::MAX_BYTES - 3)));
    }

    public function testMixedTsvPreservesExactParentAndOmitsEmptyParentField(): void
    {
        $parent = str_repeat('é', 64);
        self::assertSame([
            ['sku' => 'café', 'qty' => '2.5', 'line' => 2, 'parent_sku' => ' Café, "A" '],
            ['sku' => 'STANDALONE', 'qty' => '1', 'line' => 4],
            ['sku' => 'OTHER-VARIANT', 'qty' => '7', 'line' => 5, 'parent_sku' => $parent],
        ], (new Sheet())->parse(
            "sku\tquantity\tparent_sku\r\ncafé\t2.500\t\" Café, \"\"A\"\" \"\r\n\r\nSTANDALONE\t1\t\r\n"
            . "OTHER-VARIANT\t7\t" . $parent
        ));
    }

    public function testRendersAnEditableMixedSheetAndKeepsTheStandaloneFormat(): void
    {
        $lines = [
            ['sku' => 'Café, "A"', 'qty' => '2.5', 'line' => 8, 'parent_sku' => ' Parent, "É" '],
            ['sku' => 'SKU', 'qty' => '7', 'line' => 16],
        ];
        $csv = Sheet::render($lines);
        self::assertSame(
            "sku,qty,parent_sku\n\"Café, \"\"A\"\"\",\"2.5\",\" Parent, \"\"É\"\" \"\n\"SKU\",\"7\",\"\"\n",
            $csv
        );
        $lines[0]['line'] = 2;
        $lines[1]['line'] = 3;
        self::assertSame($lines, (new Sheet())->parse($csv));
        self::assertSame("\"SKU\",\"7\"\n", Sheet::render([$lines[1]]));
        self::assertSame('', Sheet::render([]));
    }

    #[DataProvider('invalidSheets')]
    public function testRejectsInvalidSheetsWithoutEchoingInput(string $text, string $message): void
    {
        try {
            (new Sheet())->parse($text);
            self::fail('Expected a localized validation error.');
        } catch (LocalizedException $exception) {
            self::assertStringContainsString($message, $exception->getMessage());
            self::assertStringNotContainsString('private-secret', $exception->getMessage());
        }
    }

    public static function invalidSheets(): iterable
    {
        yield 'empty' => ['', 'Enter at least one'];
        yield 'blank' => [" \n\t\r\n", 'Enter at least one'];
        yield 'header only' => ["\nsku,qty\n", 'Enter at least one'];
        yield 'invalid encoding' => ["A,1\n\xFF,2", 'valid UTF-8'];
        yield 'byte limit' => [str_repeat(' ', Sheet::MAX_BYTES + 1), '32768'];
        yield 'product limit' => [implode("\n", array_map(static fn ($i) => "SKU-$i,1", range(1, 51))), '50 products'];
        yield 'duplicate' => ["sku,qty\nprivate-secret,1\n\nprivate-secret,2", 'Line 4 repeats the SKU from line 2'];
        yield 'empty SKU' => [',1', 'Line 1 must contain a nonblank SKU'];
        yield 'unicode blank SKU' => ["\u{00a0},1", 'nonblank SKU'];
        yield 'long SKU' => [str_repeat('é', 65) . ',1', 'at most 64'];
        yield 'control SKU' => ["A\x00B,1", 'without control characters'];
        yield 'tab in CSV SKU' => ["A,1\nB\tC,2", 'without control characters'];
        yield 'missing quantity' => ['A', 'exactly an SKU and a quantity'];
        yield 'extra field' => ['A,1,2', 'exactly an SKU and a quantity'];
        yield 'missing variant header' => ['CHILD,1,PARENT', 'starts with a sku,qty,parent_sku header'];
        yield 'inexact variant header' => ["sku,qty,Parent_SKU\nCHILD,1,PARENT", 'starts with a sku,qty,parent_sku header'];
        yield 'missing parent field in mixed sheet' => ["sku,qty,parent_sku\nA,1", 'a parent SKU field'];
        yield 'extra field in mixed sheet' => ["sku,qty,parent_sku\nA,1,PARENT,EXTRA", 'a parent SKU field'];
        yield 'self-parent' => ["sku,qty,parent_sku\nprivate-secret,1,private-secret", 'different SKUs'];
        yield 'duplicate child across parents' => ["sku,qty,parent_sku\nA,1,PARENT-1\nA,1,PARENT-2", 'repeats the SKU'];
        yield 'duplicate child as standalone' => ["sku,qty,parent_sku\nA,1,PARENT\nA,1,", 'repeats the SKU'];
        yield 'blank parent SKU' => ["sku,qty,parent_sku\nA,1,\u{00a0}", 'nonblank parent SKU'];
        yield 'long parent SKU' => ["sku,qty,parent_sku\nA,1," . str_repeat('é', 65), 'at most 64'];
        yield 'control character in parent SKU' => ["sku,qty,parent_sku\nA,1,private-secret\x00P", 'without control characters'];
        yield 'price export' => ['sku,name,kind,quantity,unit_price,currency,includes_tax,ends_at', 'exactly an SKU and a quantity'];
        yield 'mixed delimiters' => ["sku,qty\nA\t2", 'exactly an SKU and a quantity'];
        yield 'unclosed quote' => ["\"A,1", 'invalid quoting'];
        yield 'multiline quote' => ["\"A\nB\",1", 'invalid quoting'];
        yield 'quote in bare field' => ['A"B,1', 'invalid quoting'];
        yield 'text after closing quote' => ['"A"x,1', 'invalid quoting'];
        yield 'unescaped quote' => ['"A"B",1', 'invalid quoting'];
        yield 'duplicate header' => ["sku,qty\nsku,qty", 'positive quantity'];
        yield 'nonexact header' => ["SKU,qty\nA,1", 'positive quantity'];
        foreach (['', '0', '000.0000', '-1', '+1', '1e2', '.5', '1.', '1.00001', '100000000', ' 1', '1 ', 'NaN', '1,5'] as $qty) {
            yield 'invalid quantity ' . $qty => ['private-secret,' . $qty, $qty === '1,5' ? 'exactly an SKU and a quantity' : 'positive quantity'];
        }
    }
}
