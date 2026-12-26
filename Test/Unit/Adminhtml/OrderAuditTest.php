<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Adminhtml;

use KramKit\CustomerSpecificPricing\Block\Adminhtml\OrderAudit;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\DataObject;
use Magento\Framework\Registry;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\TestCase;

class OrderAuditTest extends TestCase
{
    public function testRoleWithoutViewPermissionReceivesNoAuditData(): void
    {
        $block = $this->block(false);
        $registry = $this->createMock(Registry::class);
        $registry->expects(self::never())->method('registry');
        (new \ReflectionProperty($block, 'registry'))->setValue($block, $registry);
        self::assertSame([], $block->getAuditRows());
    }

    public function testAuditIncludesExactOrderedSkusAndRecordedIds(): void
    {
        $block = $this->block(true);
        $order = $this->createStub(Order::class);
        $order->method('getAllItems')->willReturn([
            new DataObject(['sku' => 'Unpriced', 'kramkit_price_id' => null]),
            new DataObject(['sku' => 'Child-Ü', 'kramkit_price_id' => '12'])
        ]);
        $registry = $this->createStub(Registry::class);
        $registry->method('registry')->willReturn($order);
        (new \ReflectionProperty($block, 'registry'))->setValue($block, $registry);
        self::assertSame([['sku' => 'Child-Ü', 'agreement_id' => 12]], $block->getAuditRows());
    }

    public function testHistoricalListLinksRequireListPermission(): void
    {
        foreach ([true, false] as $allowed) {
            $block = $this->createPartialMock(OrderAudit::class, ['getUrl']);
            $block->expects(self::exactly($allowed ? 2 : 1))->method('getUrl')->willReturnCallback(
                static fn (string $route, array $params): string => $route . '?' . http_build_query($params)
            );
            $acl = $this->createStub(AuthorizationInterface::class);
            $acl->method('isAllowed')->willReturnCallback(static fn (string $permission): bool =>
                $permission === 'KramKit_CustomerSpecificPricing::view'
                || ($allowed && $permission === 'KramKit_CustomerSpecificPricing::lists')
            );
            $select = $this->createStub(Select::class);
            foreach (['from', 'joinLeft', 'where'] as $method) {
                $select->method($method)->willReturnSelf();
            }
            $connection = $this->createMock(AdapterInterface::class);
            $connection->method('select')->willReturn($select);
            $connection->expects(self::once())->method('fetchAll')->with($select)->willReturn([
                ['agreement_id' => '12', 'price_list_id' => null],
                ['agreement_id' => '13', 'price_list_id' => '51', 'code' => 'studio', 'revision' => '3']
            ]);
            $resources = $this->createStub(ResourceConnection::class);
            $resources->method('getTableName')->willReturnArgument(0);
            $resources->method('getConnection')->willReturn($connection);
            (new \ReflectionProperty(OrderAudit::class, 'resources'))->setValue($block, $resources);
            (new \ReflectionProperty($block, '_authorization'))->setValue($block, $acl);
            $links = $block->getSources([['agreement_id' => 12], ['agreement_id' => 13], ['agreement_id' => 14]]);
            self::assertSame('customerpricing/agreement/index?agreement_id=12', $links[12]['url']);
            self::assertArrayNotHasKey(14, $links);
            if ($allowed) {
                self::assertSame('customerpricing/pricelist/index?list_id=51', $links[13]['url']);
                self::assertSame('studio, revision 3', (string)$links[13]['label']);
            } else {
                self::assertArrayNotHasKey(13, $links);
            }
        }
    }

    private function block(bool $allowed): OrderAudit
    {
        $block = (new \ReflectionClass(OrderAudit::class))->newInstanceWithoutConstructor();
        $authorization = $this->createMock(AuthorizationInterface::class);
        $authorization->expects(self::once())->method('isAllowed')->with('KramKit_CustomerSpecificPricing::view')->willReturn($allowed);
        (new \ReflectionProperty($block, '_authorization'))->setValue($block, $authorization);
        return $block;
    }
}
