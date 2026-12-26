<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\PriceList;

use KramKit\CustomerSpecificPricing\Model\Agreement\InputValidator;
use KramKit\CustomerSpecificPricing\Model\PriceList\Demand;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DemandTest extends TestCase
{
    private const HEADER = 'customer_id,sku,qty,occurrences';

    public function testSampleAcceptsUtf8BomCrLfAndExactCsvFields(): void
    {
        $csv = "\xEF\xBB\xBF" . self::HEADER . "\r\n"
            . "17,\" SKU-É,東京 \"\"large\"\" \",01.250,999999999\r\n"
            . "17,\" sku-É,東京 \"\"large\"\" \",1.2500,1\r\n"
            . "18,SKU\\01,0.0001,2\r\n";

        self::assertSame([
            'rows' => [
                ['customer_id' => 17, 'sku' => ' SKU-É,東京 "large" ', 'qty' => '1.2500', 'occurrences' => 999999999],
                ['customer_id' => 17, 'sku' => ' sku-É,東京 "large" ', 'qty' => '1.2500', 'occurrences' => 1],
                ['customer_id' => 18, 'sku' => 'SKU\\01', 'qty' => '0.0001', 'occurrences' => 2]
            ],
            'truncated' => false
        ], $this->demand()->sample($csv));
    }

    public function testSampleRejectsDuplicatePurchaseWithEquivalentQuantity(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Row 3 repeats a purchase. Combine its occurrences with the earlier row.');
        $this->demand()->sample(self::HEADER . "\n17,SKU-É,1,4\n17,SKU-É,01.0000,1\n");
    }

    public function testSampleAllowsOneHundredRowsAndNoFinalNewline(): void
    {
        $rows = array_map(static fn (int $id): string => "$id,SKU-01,1,2", range(1, 100));
        $result = $this->demand()->sample(implode("\n", [self::HEADER, ...$rows]));

        self::assertCount(100, $result['rows']);
        self::assertFalse($result['truncated']);
        self::assertSame(100, $result['rows'][99]['customer_id']);
    }

    #[DataProvider('malformedSamples')]
    public function testSampleRejectsInvalidGrammarAndLimits(string $csv, string $message): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage($message);
        $this->demand()->sample($csv);
    }

    public static function malformedSamples(): iterable
    {
        $header = self::HEADER . "\n";
        $quantityOrCount = 'Check the positive quantity and whole number of purchases on row 2.';
        $customerOrSku = 'Check the customer ID and exact SKU on row 2.';
        $malformed = 'Row 2: malformed CSV or unsupported control characters.';
        yield 'invalid UTF-8' => [$header . "1,SKU-\xC3\x28,1,1", 'Enter a UTF-8 demand sample no larger than 32 KiB.'];
        yield 'over byte limit' => [str_repeat('A', 32769), 'Enter a UTF-8 demand sample no larger than 32 KiB.'];
        yield 'unexpected header order' => ["sku,customer_id,qty,occurrences\nx,1,1,1", 'Start with the header customer_id,sku,qty,occurrences.'];
        yield 'missing rows' => [$header, 'Enter between 1 and 100 demand rows.'];
        yield 'too many rows' => [$header . str_repeat("1,SKU,1,1\n", 101), 'Enter between 1 and 100 demand rows.'];
        yield 'embedded record break' => [$header . "1,\"two\nlines\",1,1", $malformed];
        yield 'control character' => [$header . "1,SKU\tX,1,1", $malformed];
        yield 'unescaped quote' => [$header . '1,"SKU"text,1,1', $malformed];
        yield 'backslash used as quote escape' => [$header . '1,"SKU\"X",1,1', $malformed];
        yield 'extra field' => [$header . '1,SKU,1,1,extra', 'Enter exactly four fields on row 2.'];
        yield 'customer zero' => [$header . '0,SKU,1,1', $customerOrSku];
        yield 'customer too large' => [$header . '4294967296,SKU,1,1', $customerOrSku];
        yield 'missing SKU' => [$header . '1,,1,1', $customerOrSku];
        yield 'SKU too long' => [$header . '1,' . str_repeat('É', 65) . ',1,1', $customerOrSku];
        yield 'quantity zero' => [$header . '1,SKU,0.0000,1', $quantityOrCount];
        yield 'quantity too precise' => [$header . '1,SKU,1.00001,1', $quantityOrCount];
        yield 'quantity has too many whole digits' => [$header . '1,SKU,100000000,1', $quantityOrCount];
        yield 'quantity in scientific notation' => [$header . '1,SKU,1e2,1', $quantityOrCount];
        yield 'zero occurrences' => [$header . '1,SKU,1,0', $quantityOrCount];
        yield 'negative occurrences' => [$header . '1,SKU,1,-1', $quantityOrCount];
        yield 'fractional occurrences' => [$header . '1,SKU,1,1.0', $quantityOrCount];
        yield 'over occurrence limit' => [$header . '1,SKU,1,1000000000', $quantityOrCount];
    }

    public function testHistoryGroupsRepeatedPurchasesAndRetainsExactSkuAndPerPurchaseQuantity(): void
    {
        $repeat = ['customer_id' => '17', 'sku' => 'SKU-É', 'qty' => '1.2500'];
        $lines = array_fill(0, 97, $repeat);
        $lines[] = array_replace($repeat, ['sku' => 'sku-É']);
        $lines[] = array_replace($repeat, ['qty' => '2.5000']);
        $lines[] = array_replace($repeat, ['customer_id' => '18']);
        $lines[] = array_replace($repeat, ['customer_id' => '19']);

        $select = $this->createStub(Select::class);
        foreach (['from', 'joinInner', 'joinLeft', 'where', 'exists', 'order', 'limit'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $adapter = $this->createMock(AdapterInterface::class);
        $adapter->method('select')->willReturn($select);
        $adapter->expects(self::once())->method('fetchAll')->with($select)->willReturn($lines);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($adapter);
        $resource->method('getTableName')->willReturnArgument(0);

        self::assertSame([
            'rows' => [
                ['customer_id' => 17, 'sku' => 'SKU-É', 'qty' => '1.2500', 'occurrences' => 97],
                ['customer_id' => 17, 'sku' => 'sku-É', 'qty' => '1.2500', 'occurrences' => 1],
                ['customer_id' => 17, 'sku' => 'SKU-É', 'qty' => '2.5000', 'occurrences' => 1],
                ['customer_id' => 18, 'sku' => 'SKU-É', 'qty' => '1.2500', 'occurrences' => 1]
            ],
            'truncated' => true
        ], (new Demand($resource, new InputValidator()))->history([
            'draft' => ['list_id' => 20, 'previous_id' => 18, 'website_id' => 3],
            'store_id' => 12, 'at' => 1798759800
        ], 7));
    }

    private function demand(): Demand
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        return new Demand($resource, new InputValidator());
    }
}
