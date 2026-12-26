<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Reminder;

use KramKit\CustomerSpecificPricing\Model\Reminder\Settings;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SettingsTest extends TestCase
{
    private const PATH = 'kramkit_customer_pricing/reminder/';

    public function testDisabledDigestDoesNotReadAnyOtherSettings(): void
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->expects(self::once())->method('getValue')
            ->with(self::PATH . 'enabled', ScopeInterface::SCOPE_WEBSITE, 4)
            ->willReturn('0');

        self::assertNull((new Settings($config))->get(4));
    }

    public function testEnabledDigestUsesOnlyWebsiteSettings(): void
    {
        $settings = $this->settings([
            'enabled' => '1',
            'recipient' => '  pricing+catalog@example.com ',
            'days' => '7',
            'hour' => '0',
        ]);

        self::assertSame(
            ['recipient' => 'pricing+catalog@example.com', 'days' => 7, 'hour' => 0],
            $settings->get(4)
        );
    }

    #[DataProvider('invalidSettings')]
    public function testInvalidEnabledSettingsAreReportedWithoutTheRecipient(array $override): void
    {
        $settings = $this->settings($override + [
            'enabled' => '1',
            'recipient' => 'internal@example.com',
            'days' => '30',
            'hour' => '8',
        ]);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessageMatches(
            '/\ACheck the recipient email, look-ahead window, and delivery hour for the price expiration digest\.\z/'
        );
        $settings->get(4);
    }

    public static function invalidSettings(): iterable
    {
        yield 'missing address' => [['recipient' => '']];
        yield 'address list' => [['recipient' => 'internal@example.com, buyer@example.com']];
        yield 'display name' => [['recipient' => 'Internal Team <internal@example.com>']];
        yield 'unsupported window' => [['days' => '14']];
        yield 'fractional window' => [['days' => 7.5]];
        yield 'hour out of range' => [['hour' => '24']];
        yield 'hour with extra text' => [['hour' => '8 UTC']];
        yield 'boolean hour' => [['hour' => true]];
    }

    private function settings(array $values): Settings
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->expects(self::exactly(4))->method('getValue')
            ->willReturnCallback(static function (string $path, string $scope, int $id) use ($values): mixed {
                self::assertSame(ScopeInterface::SCOPE_WEBSITE, $scope);
                self::assertSame(4, $id);
                self::assertStringStartsWith(self::PATH, $path);
                return $values[substr($path, strlen(self::PATH))];
            });
        return new Settings($config);
    }
}
