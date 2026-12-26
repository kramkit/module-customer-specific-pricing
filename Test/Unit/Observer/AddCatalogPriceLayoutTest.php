<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Observer;

use KramKit\CustomerSpecificPricing\Model\Config;
use KramKit\CustomerSpecificPricing\Observer\AddCatalogPriceLayout;
use Magento\Framework\Event\Observer;
use Magento\Framework\View\Layout\ProcessorInterface;
use Magento\Framework\View\LayoutInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AddCatalogPriceLayoutTest extends TestCase
{
    #[DataProvider('catalogPages')]
    public function testOverlayHandleIsAddedOnlyForEnabledCatalogPages(
        string $action,
        string $handle,
        bool $enabled
    ): void {
        $update = $this->createMock(ProcessorInterface::class);
        $update->method('getHandles')->willReturn(['default', $action]);
        $update->expects($enabled ? self::once() : self::never())->method('addHandle')->with($handle);
        $layout = $this->createStub(LayoutInterface::class);
        $layout->method('getUpdate')->willReturn($update);

        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn('4');
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);
        $config = $this->createMock(Config::class);
        $config->expects(self::once())->method('isCatalogPricesEnabled')->with(4)->willReturn($enabled);

        (new AddCatalogPriceLayout($config, $storeManager))->execute(new Observer([
            'full_action_name' => $action,
            'layout' => $layout,
        ]));
    }

    public static function catalogPages(): iterable
    {
        foreach ([
            'catalog_product_view' => 'kramkit_customer_pricing_product',
            'catalog_category_view' => 'kramkit_customer_pricing_category',
            'catalogsearch_result_index' => 'kramkit_customer_pricing_search',
        ] as $action => $handle) {
            yield "$action enabled" => [$action, $handle, true];
            yield "$action disabled" => [$action, $handle, false];
        }
    }

    public function testAccountPageSkipsLayoutAndStoreLookups(): void
    {
        $layout = $this->createMock(LayoutInterface::class);
        $layout->expects(self::never())->method('getUpdate');
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->expects(self::never())->method('getStore');
        $config = $this->createMock(Config::class);
        $config->expects(self::never())->method('isCatalogPricesEnabled');

        (new AddCatalogPriceLayout($config, $storeManager))->execute(new Observer([
            'full_action_name' => 'kramkitpricing_account_index',
            'layout' => $layout,
        ]));
    }

    public function testPartialLayoutWithoutCatalogPageHandleSkipsStoreLookup(): void
    {
        $update = $this->createMock(ProcessorInterface::class);
        $update->method('getHandles')->willReturn(['catalog_product_prices']);
        $update->expects(self::never())->method('addHandle');
        $layout = $this->createStub(LayoutInterface::class);
        $layout->method('getUpdate')->willReturn($update);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->expects(self::never())->method('getStore');
        $config = $this->createMock(Config::class);
        $config->expects(self::never())->method('isCatalogPricesEnabled');

        (new AddCatalogPriceLayout($config, $storeManager))->execute(new Observer([
            'full_action_name' => 'catalog_product_view',
            'layout' => $layout,
        ]));
    }
}
