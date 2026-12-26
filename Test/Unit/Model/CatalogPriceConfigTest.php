<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Model;

use KramKit\CustomerSpecificPricing\Model\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CatalogPriceConfigTest extends TestCase
{
    public function testCatalogPricesAreEnabledByDefaultWhenMainPricingIsEnabled(): void
    {
        $xml = simplexml_load_file(dirname(__DIR__, 3) . '/etc/config.xml');
        $defaults = $xml->default->kramkit_customer_pricing->general;
        self::assertSame('0', (string)$defaults->enabled);
        self::assertSame('1', (string)$defaults->catalog_prices);
    }

    #[DataProvider('settings')]
    public function testCatalogPricesRequireMainAndCatalogSwitchesAtStoreScope(
        int $storeId,
        array $enabled,
        bool $expected
    ): void {
        $settings = $this->createStub(ScopeConfigInterface::class);
        $settings->method('isSetFlag')->willReturnCallback(
            static function (string $path, string $scope, int $id) use ($storeId, $enabled): bool {
                self::assertSame(ScopeInterface::SCOPE_STORE, $scope);
                self::assertSame($storeId, $id);
                return in_array($path, $enabled, true);
            }
        );

        self::assertSame($expected, (new Config($settings))->isCatalogPricesEnabled($storeId));
    }

    public static function settings(): iterable
    {
        $main = 'kramkit_customer_pricing/general/enabled';
        $catalog = 'kramkit_customer_pricing/general/catalog_prices';
        yield 'both enabled' => [4, [$main, $catalog], true];
        yield 'main disabled' => [4, [$catalog], false];
        yield 'catalog disabled' => [4, [$main], false];
        yield 'admin store' => [0, [$main, $catalog], false];
    }
}
