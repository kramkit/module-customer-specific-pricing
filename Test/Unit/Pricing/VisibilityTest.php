<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Pricing;

use KramKit\CatalogPermissions\Api\BuyerContextInterface;
use KramKit\CustomerSpecificPricing\Model\Pricing\Visibility;
use Magento\Framework\Module\Manager;
use Magento\Framework\ObjectManager\TMap;
use Magento\Framework\ObjectManager\TMapFactory;
use PHPUnit\Framework\TestCase;

final class VisibilityTest extends TestCase
{
    public function testDisabledProviderIsNeverResolved(): void
    {
        $modules = $this->createStub(Manager::class);
        $modules->method('isEnabled')->willReturn(false);
        $factory = $this->createMock(TMapFactory::class);
        $factory->expects(self::never())->method('createSharedObjectsMap');
        self::assertTrue((new Visibility($modules, $factory))->allows(1, 10, 77));
    }

    public function testSharedProviderRechecksEveryDecisionIncludingAccountAndStoreChanges(): void
    {
        if (!interface_exists(BuyerContextInterface::class)) {
            self::markTestSkipped('Requires the optional Catalog Permissions provider.');
        }
        $modules = $this->createStub(Manager::class);
        $modules->method('isEnabled')->willReturn(true);
        $access = $this->createMock(BuyerContextInterface::class);
        $allow = ['customer_id' => 10, 'store_id' => 1, 'price_visible' => true, 'can_buy' => true];
        $access->expects(self::exactly(5))->method('forProduct')->with(77)
            ->willReturnOnConsecutiveCalls(
                $allow,
                $allow,
                $allow,
                ['price_visible' => false] + $allow,
                ['can_buy' => false] + $allow
            );
        $map = $this->createMock(TMap::class);
        $map->expects(self::once())->method('offsetGet')->with('buyer')->willReturn($access);
        $factory = $this->createMock(TMapFactory::class);
        $factory->expects(self::once())->method('createSharedObjectsMap')->willReturn($map);
        $visibility = new Visibility($modules, $factory);
        self::assertTrue($visibility->allows(1, 10, 77));
        self::assertFalse($visibility->allows(1, 11, 77));
        self::assertFalse($visibility->allows(2, 10, 77));
        self::assertFalse($visibility->allows(1, 10, 77));
        self::assertFalse($visibility->allows(1, 10, 77));
    }
}
