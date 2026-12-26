<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Agreement;

use KramKit\CustomerSpecificPricing\Model\Agreement\InputValidator;
use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use Magento\Customer\Model\Config\Share;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\SelectRenderer;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class AgreementManagerTest extends TestCase
{
    private const AGREEMENT = [
        'website_id' => 2,
        'customer_id' => 17,
        'sku' => 'Exact-SKU',
        'currency_code' => 'EUR',
        'min_qty' => '1.25',
        'price_type' => 'percent',
        'price_value' => '12.5',
        'starts_at' => '2026-03-01 10:00:00',
        'ends_at' => '2026-03-01 12:00:00'
    ];

    private Mysql&MockObject $connection;
    private Share&MockObject $sharing;
    private AgreementManager $manager;
    private int $transactionLevel = 0;

    protected function setUp(): void
    {
        $this->connection = $this->createPartialMock(Mysql::class, [
            'select', 'quote', 'fetchRow', 'fetchAll', 'fetchOne', 'getTransactionLevel', 'beginTransaction',
            'commit', 'rollBack', 'insert', 'lastInsertId', 'update'
        ]);
        $this->connection->method('getTransactionLevel')->willReturnCallback(fn (): int => $this->transactionLevel);
        $this->connection->method('select')->willReturnCallback(
            fn (): Select => new Select($this->connection, new SelectRenderer([]))
        );
        $this->connection->method('quote')->willReturnCallback(
            static fn (mixed $value): string => is_int($value) ? (string) $value : "'" . $value . "'"
        );

        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnCallback(static fn (string $name): string => 'p_' . $name);
        $website = $this->createStub(Website::class);
        $website->method('getBaseCurrencyCode')->willReturn('EUR');
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getWebsite')->willReturn($website);
        $this->sharing = $this->createMock(Share::class);

        $this->manager = new AgreementManager($resource, $storeManager, $this->sharing, new InputValidator());
    }

    public function testCreatesAgreementWithAnInclusiveStartExclusiveEndAndAudit(): void
    {
        $this->sharing->expects(self::once())->method('isGlobalScope')->willReturn(true);
        $this->prepareEligibleRecords(false);
        $this->connection->expects(self::once())->method('commit');
        $this->connection->expects(self::never())->method('rollBack');
        $this->connection->expects(self::once())
            ->method('insert')
            ->with('p_kramkit_customer_price', self::callback(static function (array $row): bool {
                self::assertSame(9, $row['product_id']);
                self::assertSame('1.2500', $row['min_qty']);
                self::assertSame('12.5000', $row['price_value']);
                self::assertSame(0, $row['created_by']);
                self::assertMatchesRegularExpression(
                    '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
                    $row['created_at']
                );
                self::assertArrayNotHasKey('sku', $row);
                return true;
            }));
        $this->connection->method('lastInsertId')->willReturn('25');

        self::assertSame(25, $this->manager->create(self::AGREEMENT, 0));
    }

    public function testRollsBackAnOverlappingAgreementWithoutWriting(): void
    {
        $this->sharing->expects(self::once())->method('isGlobalScope')->willReturn(true);
        $this->prepareEligibleRecords('19');
        $this->connection->expects(self::once())->method('rollBack');
        $this->connection->expects(self::never())->method('insert');
        $this->connection->expects(self::never())->method('commit');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('already overlaps');
        $this->manager->create(self::AGREEMENT, 7);
    }

    public function testAnOverlapLeavesTheOuterTransactionToTheCaller(): void
    {
        $this->transactionLevel = 1;
        $this->sharing->expects(self::once())->method('isGlobalScope')->willReturn(true);
        $this->prepareEligibleRecords('19');
        $this->connection->expects(self::never())->method('rollBack');
        $this->connection->expects(self::never())->method('insert');
        $this->connection->expects(self::never())->method('commit');

        $this->expectException(LocalizedException::class);
        $this->manager->create(self::AGREEMENT, 7);
    }

    public function testRejectsAnotherWebsiteForPerWebsiteCustomerSharing(): void
    {
        $this->sharing->expects(self::once())->method('isGlobalScope')->willReturn(false);
        $this->connection->method('fetchRow')->willReturn(['website_id' => '1']);
        $this->connection->expects(self::once())->method('rollBack');
        $this->connection->expects(self::never())->method('fetchAll');
        $this->connection->expects(self::never())->method('insert');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('does not belong to the website');
        $this->manager->create(self::AGREEMENT, 7);
    }

    public function testRejectsCurrencyMismatchBeforeOpeningTransaction(): void
    {
        $this->sharing->expects(self::never())->method('isGlobalScope');
        $this->connection->expects(self::never())->method('beginTransaction');
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('website base currency');
        $this->manager->create(array_replace(self::AGREEMENT, ['currency_code' => 'USD']), 7);
    }

    public function testRevokeUpdatesAuditFieldsOnlyWhileUnrevoked(): void
    {
        $this->sharing->expects(self::never())->method('isGlobalScope');
        $this->connection->expects(self::once())
            ->method('update')
            ->with(
                'p_kramkit_customer_price',
                self::callback(static function (array $row): bool {
                    self::assertSame(['revoked_at', 'revoked_by'], array_keys($row));
                    self::assertSame(11, $row['revoked_by']);
                    self::assertMatchesRegularExpression(
                        '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
                        $row['revoked_at']
                    );
                    return true;
                }),
                ['agreement_id = ?' => 25, 'revoked_at IS NULL', 'external_source IS NULL', 'price_list_id IS NULL']
            )
            ->willReturn(1);

        $this->manager->revoke(25, 11);
    }

    public function testRevokeRejectsMissingOrPreviouslyRevokedAgreement(): void
    {
        $this->sharing->expects(self::never())->method('isGlobalScope');
        $this->connection->expects(self::once())->method('update')->willReturn(0);

        $this->expectException(LocalizedException::class);
        $this->manager->revoke(25, 11);
    }

    public function testSearchJoinsLiveSkuAndAppliesExactFilterAndPagination(): void
    {
        $this->sharing->expects(self::never())->method('isGlobalScope');
        $row = ['agreement_id' => 29, 'sku' => 'Updated-SKU'];
        $this->connection->expects(self::once())->method('fetchAll')->willReturnCallback(
            static function (Select $select) use ($row): array {
                self::assertSame('p_catalog_product_entity', $select->getPart(Select::FROM)['product']['tableName']);
                self::assertSame([['agreement.agreement_id', 'DESC']], $select->getPart(Select::ORDER));
                self::assertSame(51, $select->getPart(Select::LIMIT_COUNT));
                self::assertSame(5, $select->getPart(Select::LIMIT_OFFSET));
                self::assertContains(
                    "AND (CAST(product.sku AS BINARY) = CAST('Updated-SKU' AS BINARY))",
                    $select->getPart(Select::WHERE)
                );
                self::assertContains('(agreement.website_id = 2)', $select->getPart(Select::WHERE));
                return [$row];
            }
        );

        self::assertSame([$row], $this->manager->search(['website_id' => 2, 'sku' => 'Updated-SKU'], 51, 5));
    }

    public function testExpiryWorklistUsesAnActiveWindowAndSoonestExpiryFirst(): void
    {
        $this->sharing->expects(self::never())->method('isGlobalScope');
        $this->connection->expects(self::once())->method('fetchAll')->willReturnCallback(
            static function (Select $select): array {
                self::assertSame([
                    ['agreement.ends_at', 'ASC'], ['agreement.agreement_id', 'DESC']
                ], $select->getPart(Select::ORDER));
                $where = implode(' ', $select->getPart(Select::WHERE));
                self::assertStringContainsString('agreement.revoked_at IS NULL', $where);
                self::assertStringContainsString("agreement.starts_at IS NULL OR agreement.starts_at <= '2026-03-01 12:00:00'", $where);
                self::assertStringContainsString("agreement.ends_at > '2026-03-01 12:00:00'", $where);
                self::assertStringContainsString("agreement.ends_at <= '2026-03-31 12:00:00'", $where);
                self::assertStringContainsString('successor.revoked_at IS NULL', $select->getPart(Select::FROM)['successor']['joinCondition']);
                return [];
            }
        );
        self::assertSame([], $this->manager->search(
            ['expires_within' => '30'],
            timestamp: strtotime('2026-03-01 12:00:00 UTC')
        ));
    }

    public function testUnknownExpiryWindowsAreRejected(): void
    {
        $this->sharing->expects(self::never())->method('isGlobalScope');
        $this->connection->expects(self::never())->method('fetchAll');
        $this->expectException(LocalizedException::class);
        $this->manager->search(['expires_within' => '31']);
    }

    #[DataProvider('statusAndOwnershipPredicates')]
    public function testStatusAndOwnershipUseDatabasePredicates(
        string $status,
        string $ownership,
        array $statusPredicates,
        string $ownershipPredicate
    ): void {
        $this->sharing->expects(self::never())->method('isGlobalScope');
        $this->connection->expects(self::once())->method('fetchAll')->willReturnCallback(
            static function (Select $select) use ($statusPredicates, $ownershipPredicate): array {
                $where = array_map(
                    static fn (string $clause): string => str_starts_with($clause, 'AND ') ? substr($clause, 4) : $clause,
                    $select->getPart(Select::WHERE)
                );
                self::assertSame(
                    [...$statusPredicates, $ownershipPredicate, '(agreement.price_list_id IS NULL)'],
                    $where
                );
                self::assertSame([['agreement.agreement_id', 'DESC']], $select->getPart(Select::ORDER));
                self::assertSame(26, $select->getPart(Select::LIMIT_COUNT));
                self::assertSame(25, $select->getPart(Select::LIMIT_OFFSET));
                return [['agreement_id' => 45]];
            }
        );

        self::assertSame([['agreement_id' => 45]], $this->manager->search([
            'agreement_status' => $status, 'agreement_ownership' => $ownership
        ], 26, 25, strtotime('2026-03-01 12:00:00 UTC')));
    }

    public static function statusAndOwnershipPredicates(): array
    {
        return [
            'current manual' => ['current', 'manual', [
                '(agreement.revoked_at IS NULL)',
                "(agreement.starts_at IS NULL OR agreement.starts_at <= '2026-03-01 12:00:00')",
                "(agreement.ends_at IS NULL OR agreement.ends_at > '2026-03-01 12:00:00')"
            ], '(agreement.external_source IS NULL)'],
            'scheduled external' => ['scheduled', 'external', [
                '(agreement.revoked_at IS NULL)',
                "(agreement.starts_at > '2026-03-01 12:00:00')",
                "(agreement.ends_at IS NULL OR agreement.ends_at > '2026-03-01 12:00:00')"
            ], '(agreement.external_source IS NOT NULL)'],
            'expired manual' => ['expired', 'manual', [
                '(agreement.revoked_at IS NULL)', "(agreement.ends_at <= '2026-03-01 12:00:00')"
            ], '(agreement.external_source IS NULL)'],
            'revoked external' => ['revoked', 'external', [
                '(agreement.revoked_at IS NOT NULL)'
            ], '(agreement.external_source IS NOT NULL)']
        ];
    }

    public function testIncompatibleStatusAndExpiryFiltersAreRejected(): void
    {
        $this->sharing->expects(self::never())->method('isGlobalScope');
        $this->connection->expects(self::never())->method('fetchAll');
        $this->expectException(LocalizedException::class);

        $this->manager->search(['agreement_status' => 'expired', 'expires_within' => '7']);
    }

    private function prepareEligibleRecords(string|false $overlap): void
    {
        $this->connection->expects($this->transactionLevel === 0 ? self::once() : self::never())
            ->method('beginTransaction');
        $this->connection->expects(self::once())->method('fetchRow')->willReturnCallback(
            static function (Select $select): array {
                self::assertTrue($select->getPart(Select::FOR_UPDATE));
                return ['website_id' => '1'];
            }
        );
        $this->connection->method('fetchAll')->willReturn([
            ['entity_id' => '9', 'type_id' => 'virtual', 'has_options' => '0']
        ]);
        $this->connection->expects(self::exactly(3))->method('fetchOne')->willReturnCallback(
            static function (Select $select) use ($overlap): string|false {
                $tableName = array_key_first($select->getPart(Select::FROM));
                if ($tableName === 'p_catalog_product_website') {
                    return '9';
                }
                if ($tableName === 'p_catalog_product_option') {
                    return false;
                }

                self::assertSame('p_kramkit_customer_price', $tableName);
                self::assertTrue($select->getPart(Select::FOR_UPDATE));
                $where = $select->getPart(Select::WHERE);
                self::assertContains('AND (revoked_at IS NULL)', $where);
                self::assertContains("AND (min_qty = '1.2500')", $where);
                self::assertContains("AND (ends_at IS NULL OR ends_at > '2026-03-01 10:00:00')", $where);
                self::assertContains("AND (starts_at IS NULL OR starts_at < '2026-03-01 12:00:00')", $where);
                return $overlap;
            }
        );
    }
}
