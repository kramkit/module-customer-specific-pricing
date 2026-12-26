<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\QuickOrder;

use KramKit\CustomerSpecificPricing\Model\QuickOrder\Retry;
use KramKit\CustomerSpecificPricing\Model\QuickOrder\Sheet;
use Magento\Customer\Model\Session;
use Magento\Framework\Session\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

final class RetryTest extends TestCase
{
    private const KEY = 'kramkit_quick_order_retry';
    private const LINES = [
        ['line' => 4, 'sku' => ' Café, "A" ', 'qty' => '2.125'],
        ['line' => 8, 'sku' => 'EXAMPLE', 'qty' => '1'],
    ];

    public function testSameBuyerAndStoreCanTakeOnlyTheExactRowsOnce(): void
    {
        [$retry, $storage] = $this->retry();
        $lines = self::LINES;
        $lines[0]['unit_price'] = '5.9900';
        $lines[0]['agreement_id'] = 17;
        $start = time();
        $retry->remember(11, 3, $lines);
        $state = $storage->getData(self::KEY);

        self::assertSame(['buyer', 'store', 'expires', 'lines'], array_keys($state));
        self::assertSame(self::LINES, $state['lines']);
        self::assertGreaterThanOrEqual($start + 900, $state['expires']);
        self::assertLessThanOrEqual(time() + 900, $state['expires']);
        self::assertSame('', $retry->take(12, 3));
        self::assertSame('', $retry->take(11, 4));
        self::assertSame($state, $storage->getData(self::KEY));

        $csv = $retry->take(11, 3);
        self::assertSame("\" Café, \"\"A\"\" \",\"2.125\"\n\"EXAMPLE\",\"1\"\n", $csv);
        self::assertSame([
            ['sku' => ' Café, "A" ', 'qty' => '2.125', 'line' => 1],
            ['sku' => 'EXAMPLE', 'qty' => '1', 'line' => 2],
        ], (new Sheet())->parse($csv));
        self::assertSame('', $retry->take(11, 3));
        self::assertNull($storage->getData(self::KEY));
    }

    public function testExpiredRowsAreCleared(): void
    {
        [$retry, $storage] = $this->retry();
        $retry->remember(11, 3, self::LINES);
        $state = $storage->getData(self::KEY);
        $state['expires'] = time();
        $storage->setData(self::KEY, $state);

        self::assertSame('', $retry->take(11, 3));
        self::assertNull($storage->getData(self::KEY));
    }

    public function testMixedRecoveryRetainsTheParentAndQuantitiesWithoutOfferData(): void
    {
        [$retry, $storage] = $this->retry();
        $lines = self::LINES;
        $lines[0]['parent_sku'] = ' Café, "Parent" ';
        $retry->remember(11, 3, [$lines[0] + ['parent_name' => 'Private parent name'], $lines[1]]);

        self::assertSame($lines, $storage->getData(self::KEY)['lines']);
        $csv = $retry->take(11, 3);
        self::assertSame(Sheet::render($lines), $csv);
        self::assertSame([
            ['sku' => ' Café, "A" ', 'qty' => '2.125', 'line' => 2, 'parent_sku' => ' Café, "Parent" '],
            ['sku' => 'EXAMPLE', 'qty' => '1', 'line' => 3],
        ], (new Sheet())->parse($csv));
        self::assertSame('', $retry->take(11, 3));
    }

    public function testClearingRecoveryLeavesOtherSessionDataInPlace(): void
    {
        [$retry, $storage] = $this->retry();
        $storage->setData('kramkit_quick_order_review', 'other state');
        $retry->remember(11, 3, self::LINES);
        $retry->clear();

        self::assertSame('', $retry->take(11, 3));
        self::assertSame('other state', $storage->getData('kramkit_quick_order_review'));
    }

    #[DataProvider('invalidRows')]
    public function testRejectsRowsThatCannotBeReparsed(array $lines): void
    {
        [$retry, $storage] = $this->retry();
        $retry->remember(11, 3, $lines);

        self::assertNull($storage->getData(self::KEY));
        self::assertSame('', $retry->take(11, 3));
    }

    public static function invalidRows(): iterable
    {
        yield 'empty' => [[]];
        yield 'invalid quantity' => [[['line' => 1, 'sku' => 'A', 'qty' => '0']]];
        yield 'newlines in SKU' => [[['line' => 1, 'sku' => "A\nB", 'qty' => '1']]];
        yield 'invalid row shape' => [[['sku' => 'A', 'qty' => '1']]];
        yield 'duplicate exact SKU' => [[self::LINES[0], self::LINES[0]]];
        yield 'self parent' => [[['line' => 1, 'sku' => 'A', 'qty' => '1', 'parent_sku' => 'A']]];
        yield 'non-string parent' => [[['line' => 1, 'sku' => 'A', 'qty' => '1', 'parent_sku' => null]]];
        yield 'newline in parent' => [[['line' => 1, 'sku' => 'A', 'qty' => '1', 'parent_sku' => "A\nB"]]];
    }

    private function retry(): array
    {
        $session = (new ReflectionClass(Session::class))->newInstanceWithoutConstructor();
        $storage = new Storage('customer');
        (new ReflectionProperty(Session::class, 'storage'))->setValue($session, $storage);
        return [new Retry($session, new Sheet()), $storage];
    }
}
