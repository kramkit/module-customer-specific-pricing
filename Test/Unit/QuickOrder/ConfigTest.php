<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\QuickOrder;

use KramKit\CustomerSpecificPricing\Model\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    public function testFreshInstallKeepsEveryBuyerPricingSwitchOff(): void
    {
        $xml = simplexml_load_file(dirname(__DIR__, 3) . '/etc/config.xml');
        $defaults = $xml->default->kramkit_customer_pricing->general;
        foreach (['enabled', 'price_book', 'quick_order'] as $field) {
            self::assertSame('0', (string)$defaults->{$field});
        }
    }

    #[DataProvider('scopes')]
    public function testAllThreeSwitchesMustBeEnabledOnTheSelectedStoreView(
        int $storeId,
        array $enabled,
        bool $expected
    ): void {
        $settings = $this->createStub(ScopeConfigInterface::class);
        $settings->method('isSetFlag')->willReturnCallback(
            static function (string $path, string $scope, int $id) use ($storeId, $enabled): bool {
                self::assertSame(ScopeInterface::SCOPE_STORE, $scope);
                self::assertSame($storeId, $id);
                return in_array($path, array_map(
                    static fn (string $field): string => 'kramkit_customer_pricing/general/' . $field,
                    $enabled
                ), true);
            }
        );
        self::assertSame($expected, (new Config($settings))->isQuickOrderEnabled($storeId));
    }

    public static function scopes(): iterable
    {
        yield 'all' => [4, ['enabled', 'price_book', 'quick_order'], true];
        yield 'disabled pricing' => [4, ['price_book', 'quick_order'], false];
        yield 'disabled book' => [4, ['enabled', 'quick_order'], false];
        yield 'disabled quick order' => [4, ['enabled', 'price_book'], false];
        yield 'admin store' => [0, ['enabled', 'price_book', 'quick_order'], false];
    }
}
