<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Sync;

use KramKit\CustomerSpecificPricing\Model\Sync\ContractManagement;
use KramKit\CustomerSpecificPricing\Model\Sync\ContractWriter;
use KramKit\CustomerSpecificPricing\Model\Sync\Receipt;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Exception\AuthorizationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ContractManagementTest extends TestCase
{
    private function actor(int $type, int $id): UserContextInterface
    {
        $actor = $this->createStub(UserContextInterface::class);
        $actor->method('getUserType')->willReturn($type);
        $actor->method('getUserId')->willReturn($id);
        return $actor;
    }

    private function receipt(): Receipt
    {
        return new Receipt([
            'revision' => 3, 'operation' => 'upsert', 'agreement_id' => 19, 'updated_at' => '2026-12-26 10:00:00',
        ], 'applied');
    }

    #[DataProvider('unauthorized')]
    public function testRejectsCustomerGuestAndMissingActorForEveryOperation(int $type, int $id): void
    {
        $writer = $this->createMock(ContractWriter::class);
        $writer->expects(self::never())->method('deliver');
        $writer->expects(self::never())->method('status');
        $service = new ContractManagement($writer, $this->actor($type, $id));
        $calls = [
            static fn () => $service->upsert('2', 'erp', 'contract', '3', '17', 'SKU', 'EUR', 'fixed', '12'),
            static fn () => $service->revoke('2', 'erp', 'contract', '3'),
            static fn () => $service->status('2', 'erp', 'contract'),
        ];
        foreach ($calls as $call) {
            try {
                $call();
                self::fail('Expected an unauthorized identity to be rejected.');
            } catch (AuthorizationException $error) {
                self::assertNotEmpty($error->getMessage());
            }
        }
    }

    public static function unauthorized(): array
    {
        return [
            [UserContextInterface::USER_TYPE_CUSTOMER, 7],
            [UserContextInterface::USER_TYPE_GUEST, 0],
            [UserContextInterface::USER_TYPE_INTEGRATION, 0],
            [UserContextInterface::USER_TYPE_ADMIN, 0],
        ];
    }

    #[DataProvider('allowedActors')]
    public function testMapsUpsertAndAuthenticatedActor(int $type): void
    {
        $writer = $this->createMock(ContractWriter::class);
        $receipt = $this->receipt();
        $writer->expects(self::once())->method('deliver')->with([[
            'website_id' => '2', 'external_source' => 'erp', 'external_id' => 'contract',
            'operation' => 'upsert', 'revision' => '3', 'customer_id' => '17', 'sku' => 'Bügel-東京',
            'currency_code' => 'EUR', 'price_type' => 'percent', 'price_value' => '12.5',
            'min_qty' => '5', 'starts_at' => '2026-01-01 00:00:00', 'ends_at' => '', 'reference' => 'Ref',
        ]], true, $type, 42)->willReturn([$receipt]);
        $service = new ContractManagement($writer, $this->actor($type, 42));
        self::assertSame($receipt, $service->upsert(
            '2', 'erp', 'contract', '3', '17', 'Bügel-東京', 'EUR', 'percent', '12.5',
            '5', '2026-01-01 00:00:00', '', 'Ref'
        ));
    }

    public static function allowedActors(): array
    {
        return [[UserContextInterface::USER_TYPE_INTEGRATION], [UserContextInterface::USER_TYPE_ADMIN]];
    }

    public function testRevokeAndStatusUseExactIdentityAndAuthenticatedActor(): void
    {
        $type = UserContextInterface::USER_TYPE_INTEGRATION;
        $key = ['website_id' => '2', 'external_source' => 'erp', 'external_id' => 'contract'];
        $receipt = $this->receipt();
        $writer = $this->createMock(ContractWriter::class);
        $writer->expects(self::once())->method('deliver')->with([
            $key + ['operation' => 'revoke', 'revision' => '4'],
        ], true, $type, 42)->willReturn([$receipt]);
        $writer->expects(self::once())->method('status')->with($key, $type, 42)->willReturn($receipt);
        $service = new ContractManagement($writer, $this->actor($type, 42));
        self::assertSame($receipt, $service->revoke('2', 'erp', 'contract', '4'));
        self::assertSame($receipt, $service->status('2', 'erp', 'contract'));
    }
}
