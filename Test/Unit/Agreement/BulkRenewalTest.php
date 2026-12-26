<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Agreement;

use KramKit\CustomerSpecificPricing\Model\Agreement\BulkRenewal;
use KramKit\CustomerSpecificPricing\Model\Agreement\InputValidator;
use KramKit\CustomerSpecificPricing\Model\Agreement\Renewal;
use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\SelectRenderer;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BulkRenewalTest extends TestCase
{
    private const END = '2099-02-01 00:00:00';
    private const FIXED = [
        'agreement_id' => '12', 'website_id' => '2', 'customer_id' => '17', 'product_id' => '9',
        'sku' => 'Part-Ü', 'currency_code' => 'EUR', 'min_qty' => '1.2500', 'price_type' => 'fixed',
        'price_value' => '18.0000', 'starts_at' => '2098-01-01 00:00:00', 'ends_at' => '2099-01-01 00:00:00',
        'reference' => 'Contract-Ü', 'firstname' => 'Zoë', 'lastname' => 'Marin'
    ];

    #[DataProvider('adjustments')]
    public function testPreviewAdjustsThePayableAmountForBothTypesAndMarksIncreases(
        string $adjustment,
        string $fixedValue,
        string $discountValue,
        int $change,
        int $increases
    ): void {
        $discount = array_replace(self::FIXED, [
            'agreement_id' => '9', 'price_type' => 'percent', 'price_value' => '20.0000',
            'customer_id' => '18', 'ends_at' => '2099-01-15 13:00:00'
        ]);
        $preview = $this->bulk([self::FIXED, $discount])->preview("12,\n9", self::END, $adjustment);
        self::assertSame($increases, $preview['increases']);
        self::assertSame([9, 12], array_keys($preview['reviews']));
        self::assertSame(['Zoë Marin', 'Zoë Marin'], array_column($preview['rows'], 'customer_name'));
        self::assertSame([$change, $change], array_column($preview['rows'], 'price_change'));
        self::assertSame('20.0000', $preview['rows'][0]['old_price_value']);
        self::assertSame('2099-01-15 13:00:00', $preview['rows'][0]['terms']['starts_at']);
        self::assertSame('2099-01-01 00:00:00', $preview['rows'][1]['terms']['starts_at']);
        self::assertSame('1.2500', $preview['rows'][1]['terms']['min_qty']);
        self::assertSame([
            'price_type' => 'fixed', 'price_value' => $fixedValue, 'ends_at' => self::END, 'reference' => 'Contract-Ü'
        ], $preview['reviews'][12]['changes']);
        self::assertSame($discountValue, $preview['reviews'][9]['changes']['price_value']);
    }

    public static function adjustments(): iterable
    {
        yield 'no adjustment' => ['', '18.0000', '20.0000', 0, 0];
        yield 'increase' => ['+5', '18.9000', '16.0000', 1, 2];
        yield 'decrease' => ['-5', '17.1000', '24.0000', -1, 0];
        yield 'rounding' => ['+0.1234', '18.0222', '19.9013', 1, 2];
    }

    #[DataProvider('unavailableRows')]
    public function testUnavailableRowsCannotBeReviewed(array $fields): void
    {
        $this->expectExceptionMessage('Agreement #12 is unavailable');
        $this->bulk([array_replace(self::FIXED, $fields)])->preview('12', self::END, '');
    }

    public static function unavailableRows(): iterable
    {
        yield 'ERP agreement' => [['external_source' => 'erp']];
        yield 'revoked agreement' => [['revoked_at' => '2025-01-01 00:00:00']];
        yield 'already scheduled' => [['current_successor_id' => '13']];
        yield 'price list with no buyer' => [['price_list_id' => '5', 'customer_id' => null]];
        yield 'price list with buyer still attached' => [['price_list_id' => '5']];
        yield 'no end date' => [['ends_at' => null]];
        yield 'expired agreement' => [['ends_at' => '2025-02-01 00:00:00']];
    }

    #[DataProvider('invalidRequests')]
    public function testInvalidRequestCannotBeReviewed(mixed $ids, mixed $end, mixed $adjustment, string $message): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage($message);
        $this->bulk([self::FIXED])->preview($ids, $end, $adjustment);
    }

    public static function invalidRequests(): iterable
    {
        yield 'empty selection' => ['', self::END, '', 'Enter between 1 and 100'];
        yield 'too many' => [implode(',', range(1, 101)), self::END, '', 'Enter between 1 and 100'];
        yield 'duplicate' => ['12, 12', self::END, '', 'only once'];
        yield 'invalid ID' => ['12.5', self::END, '', 'positive ID'];
        yield 'missing record' => ['40000', self::END, '', 'Agreement #40000 is unavailable'];
        yield 'no common end' => ['12', '', '', 'common renewal end'];
        yield 'early end' => ['12', self::FIXED['ends_at'], '', 'end time must be later'];
        yield 'zero price' => ['12', self::END, '-100', 'leave a positive price'];
        yield 'invalid adjustment' => ['12', self::END, ['5'], 'price adjustment percentage'];
    }

    public function testPreviewRejectsAnOverlappingSuccessorWindow(): void
    {
        $this->expectExceptionMessage('agreement #12 overlaps');
        $this->bulk([self::FIXED], '12')->preview('12', self::END, '');
    }

    public function testSelectionValidatesUpTo100IdsAndReturnsThemInOrder(): void
    {
        self::assertSame(range(1, 100), $this->bulk([])->validateAgreementIds(array_map('strval', range(100, 1))));
        self::assertSame([4294967295], $this->bulk([])->validateAgreementIds(['4294967295']));
    }

    #[DataProvider('invalidSelections')]
    public function testSelectionRejectsInvalidPostedIds(mixed $ids): void
    {
        $this->expectException(LocalizedException::class);
        $this->bulk([])->validateAgreementIds($ids);
    }

    public static function invalidSelections(): iterable
    {
        yield 'empty' => [null];
        yield 'scalar' => ['12'];
        yield 'associative' => [['id' => '12']];
        yield 'nested' => [[['12']]];
        yield 'comma string' => [['12, 98']];
        yield 'duplicate' => [['12', '12']];
        yield 'ID overflow' => [['4294967296']];
        yield 'too many IDs' => [range(1, 101)];
    }

    private function bulk(array $rows, string|false $overlap = false): BulkRenewal
    {
        $connection = $this->createPartialMock(Mysql::class, ['select', 'quote', 'fetchAll', 'fetchOne', 'beginTransaction']);
        $connection->expects(self::never())->method('beginTransaction');
        $connection->method('select')->willReturnCallback(fn () => new Select($connection, new SelectRenderer([])));
        $connection->method('quote')->willReturnCallback(static fn ($value) => is_array($value)
            ? implode(', ', $value)
            : "'" . $value . "'");
        $connection->method('fetchAll')->willReturn($rows);
        $connection->method('fetchOne')->willReturn($overlap);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnCallback(static fn ($table) => 'p_' . $table);
        $validator = new InputValidator();
        $renewal = new Renewal($resource, $this->createStub(AgreementManager::class), $validator);
        return new BulkRenewal($resource, $validator, $renewal);
    }
}
