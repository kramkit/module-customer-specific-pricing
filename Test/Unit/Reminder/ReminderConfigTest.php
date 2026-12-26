<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Reminder;

use KramKit\CustomerSpecificPricing\Plugin\ReminderConfig;
use Magento\Config\Model\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReminderConfigTest extends TestCase
{
    public function testMissingFieldsUseCurrentWebsiteValuesAndInheritanceReadsDefaults(): void
    {
        $reader = $this->createMock(ScopeConfigInterface::class);
        $reader->expects(self::exactly(3))->method('getValue')->willReturnMap([
            ['kramkit_customer_pricing/reminder/recipient', 'default', null, 'operations@example.com'],
            ['kramkit_customer_pricing/reminder/days', ScopeInterface::SCOPE_WEBSITE, 'shop', '7'],
            ['kramkit_customer_pricing/reminder/hour', ScopeInterface::SCOPE_WEBSITE, 'shop', '0'],
        ]);
        (new ReminderConfig($reader))->beforeSave($this->subject([
            'enabled' => ['value' => '1'],
            'recipient' => ['inherit' => '1', 'value' => 'ignore'],
        ]));
    }

    #[DataProvider('invalidFields')]
    public function testInvalidEnabledDigestBlocksTheSave(array $change): void
    {
        $reader = $this->createStub(ScopeConfigInterface::class);
        $reader->method('getValue')->willReturn('');
        $this->expectException(LocalizedException::class);
        (new ReminderConfig($reader))->beforeSave($this->subject($change + [
            'enabled' => ['value' => '1'], 'recipient' => ['value' => 'team@example.com'],
            'days' => ['value' => '30'], 'hour' => ['value' => '8'],
        ]));
    }

    public static function invalidFields(): iterable
    {
        yield 'blank' => [['recipient' => ['value' => ' ']]];
        yield 'blank default' => [['recipient' => ['inherit' => '1']]];
        yield 'multiple recipients' => [['recipient' => ['value' => 'a@example.com,b@example.com']]];
        yield 'unknown window' => [['days' => ['value' => '8']]];
        yield 'invalid hour' => [['hour' => ['value' => '24']]];
    }

    public function testOtherSectionsStoreViewsAndDisabledDigestsAreIgnored(): void
    {
        $reader = $this->createMock(ScopeConfigInterface::class);
        $reader->expects(self::never())->method('getValue');
        $validator = new ReminderConfig($reader);
        $fields = ['enabled' => ['value' => '1']];
        $validator->beforeSave($this->subject($fields, ['section' => 'other']));
        $validator->beforeSave($this->subject($fields, ['store' => 'local']));
        $validator->beforeSave($this->subject([]));
        $validator->beforeSave($this->subject(['enabled' => ['value' => '0']]));
    }

    private function subject(array $fields, array $override = []): Config
    {
        $subject = $this->createStub(Config::class);
        $values = $override + [
            'section' => 'kramkit_customer_pricing', 'website' => 'shop',
            'groups' => ['reminder' => ['fields' => $fields]],
        ];
        $subject->method('getData')->willReturnCallback(static fn($key) => $values[$key] ?? null);
        return $subject;
    }
}
