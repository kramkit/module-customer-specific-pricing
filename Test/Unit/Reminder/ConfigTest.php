<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Reminder;

use KramKit\CustomerSpecificPricing\Model\Reminder\Config\Days;
use KramKit\CustomerSpecificPricing\Model\Reminder\Config\Hour;
use KramKit\CustomerSpecificPricing\Model\Reminder\Config\RecipientBackend;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    public function testAdminFieldsAndDefaults(): void
    {
        $module = dirname(__DIR__, 3);
        $system = simplexml_load_file($module . '/etc/adminhtml/system.xml');
        $group = $system->xpath('//section[@id="kramkit_customer_pricing"]/group[@id="reminder"]')[0];

        self::assertSame('1', (string)$group['showInDefault']);
        self::assertSame('1', (string)$group['showInWebsite']);
        self::assertSame('0', (string)$group['showInStore']);
        self::assertSame([], $group->xpath('.//depends'));

        $config = simplexml_load_file($module . '/etc/config.xml');
        $defaults = $config->default->kramkit_customer_pricing->reminder;
        foreach (['enabled' => '0', 'recipient' => '', 'days' => '30', 'hour' => '8'] as $id => $value) {
            $field = $group->xpath('field[@id="' . $id . '"]')[0];
            self::assertSame('1', (string)$field['showInDefault']);
            self::assertSame('1', (string)$field['showInWebsite']);
            self::assertSame('0', (string)$field['showInStore']);
            self::assertSame($value, (string)$defaults->{$id});
        }

        self::assertSame(RecipientBackend::class, (string)$group->xpath('field[@id="recipient"]')[0]->backend_model);
        self::assertSame([7, 30, 90], array_column((new Days())->toOptionArray(), 'value'));
        self::assertSame(range(0, 23), array_column((new Hour())->toOptionArray(), 'value'));
    }

    #[DataProvider('recipients')]
    public function testRecipientBackendAcceptsOnlyOnePlainAddressOrABlank(mixed $input, ?string $expected): void
    {
        $context = $this->createStub(Context::class);
        $context->method('getEventDispatcher')->willReturn($this->createStub(ManagerInterface::class));
        $backend = new RecipientBackend(
            $context,
            $this->createStub(Registry::class),
            $this->createStub(ScopeConfigInterface::class),
            $this->createStub(TypeListInterface::class)
        );
        $backend->setValue($input);

        if ($expected === null) {
            $this->expectException(LocalizedException::class);
            $this->expectExceptionMessageMatches('/\AEnter a single email address for the price expiration digest\.\z/');
        }

        $backend->beforeSave();
        self::assertSame($expected, $backend->getValue());
    }

    public static function recipients(): iterable
    {
        yield 'blank' => [' ', ''];
        yield 'address with a plus tag' => [' pricing+catalog@example.com ', 'pricing+catalog@example.com'];
        yield 'comma-separated list' => ['pricing@example.com,buyer@example.com', null];
        yield 'semicolon-separated list' => ['pricing@example.com;buyer@example.com', null];
        yield 'display name' => ['Pricing <pricing@example.com>', null];
        yield 'injected header' => ["pricing@example.com\r\nBcc: buyer@example.com", null];
        yield 'trailing line break' => ["pricing@example.com\n", null];
        yield 'array' => [['pricing@example.com'], null];
    }
}
