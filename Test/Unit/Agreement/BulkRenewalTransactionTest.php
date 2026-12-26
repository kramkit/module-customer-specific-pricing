<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Agreement;

use KramKit\CustomerSpecificPricing\Model\Agreement\InputValidator;
use KramKit\CustomerSpecificPricing\Model\Agreement\Renewal;
use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\SelectRenderer;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

final class BulkRenewalTransactionTest extends TestCase
{
    public function testSortedLocksAndRollbackAfterTheFirstSuccessorHasBeenLinked(): void
    {
        $events = [];
        $rows = [
            12 => $this->predecessor(12, 22, 41),
            98 => $this->predecessor(98, 11, 13)
        ];
        $connection = $this->createPartialMock(Mysql::class, [
            'select', 'quote', 'fetchRow', 'fetchOne', 'getTransactionLevel', 'beginTransaction', 'commit', 'rollBack', 'update'
        ]);
        $connection->method('select')->willReturnCallback(fn () => new Select($connection, new SelectRenderer([])));
        $connection->method('quote')->willReturnCallback(static fn ($value) => "'" . $value . "'");
        $connection->method('getTransactionLevel')->willReturn(0);
        $connection->expects(self::once())->method('beginTransaction')->willReturnCallback(function () use ($connection, &$events) {
            $events[] = 'begin';
            return $connection;
        });
        $connection->expects(self::never())->method('commit');
        $connection->expects(self::once())->method('rollBack')->willReturnCallback(function () use ($connection, &$events) {
            $events[] = 'rollback';
            return $connection;
        });
        $connection->method('fetchOne')->willReturnCallback(function (Select $select) use ($rows, &$events) {
            $table = array_key_first($select->getPart(Select::FROM));
            $id = $this->queryId($select);
            $events[] = match ($table) {
                'customer_entity' => 'customer ' . $id,
                'catalog_product_entity' => 'product ' . $id,
                default => ($select->getPart(Select::FOR_UPDATE) ? 'successor ' : 'scope ') . $id
            };
            return match ($table) {
                'customer_entity' => (string) $id,
                'catalog_product_entity' => 'SKU-' . $id,
                default => $select->getPart(Select::FOR_UPDATE) ? false : $rows[$id]['customer_id']
            };
        });
        $connection->method('fetchRow')->willReturnCallback(function (Select $select) use ($rows, &$events) {
            self::assertTrue($select->getPart(Select::FOR_UPDATE));
            $id = $this->queryId($select);
            $events[] = 'agreement ' . $id;
            return $rows[$id];
        });
        $connection->expects(self::once())->method('update')->willReturnCallback(
            function ($table, $fields, $where) use (&$events): int {
                self::assertSame('kramkit_customer_price', $table);
                self::assertSame(['renews_id' => 12], $fields);
                self::assertSame(101, $where['agreement_id = ?']);
                $events[] = 'link 101';
                return 1;
            }
        );
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnCallback(static fn ($table) => $table);
        $manager = $this->createMock(AgreementManager::class);
        $manager->expects(self::exactly(2))->method('create')->willReturnCallback(
            function (array $input, int $actorId) use (&$events): int {
                self::assertSame(7, $actorId);
                $events[] = 'create ' . $input['sku'];
                if ($input['sku'] === 'SKU-13') {
                    throw new LocalizedException(__('An agreement already overlaps this period.'));
                }
                return 101;
            }
        );

        $renewal = new Renewal($resource, $manager, new InputValidator());
        $reviews = [];
        foreach ([98, 12] as $id) {
            $reviews[$id] = [
                'changes' => [
                    'price_type' => 'fixed', 'price_value' => '30.0000', 'ends_at' => '2099-04-01 00:00:00',
                    'reference' => 'Account pricing'
                ],
                'snapshot' => $renewal->snapshot($rows[$id])
            ];
        }
        try {
            $renewal->scheduleMany($reviews, 7);
            self::fail('Expected the second renewal to fail.');
        } catch (LocalizedException $error) {
            self::assertStringContainsString('Agreement #98', $error->getMessage());
            self::assertStringContainsString('already overlaps', $error->getMessage());
        }

        self::assertSame([
            'begin', 'scope 12', 'scope 98', 'customer 11', 'customer 22', 'agreement 12', 'agreement 98',
            'product 13', 'product 41', 'successor 12', 'successor 98', 'create SKU-41', 'link 101',
            'create SKU-13', 'rollback'
        ], $events);
    }

    private function predecessor(int $agreementId, int $customerId, int $productId): array
    {
        return [
            'agreement_id' => (string) $agreementId, 'customer_id' => (string) $customerId,
            'product_id' => (string) $productId, 'sku' => 'SKU-' . $productId, 'website_id' => '1',
            'currency_code' => 'EUR', 'min_qty' => '1.0000', 'price_type' => 'fixed', 'price_value' => '28.0000',
            'ends_at' => '2099-03-01 00:00:00'
        ];
    }

    private function queryId(Select $select): int
    {
        preg_match("/= '(\\d+)'/", $select->getPart(Select::WHERE)[0], $matches);
        return (int) $matches[1];
    }
}
