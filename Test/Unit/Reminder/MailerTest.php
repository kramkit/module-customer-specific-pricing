<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Reminder;

use KramKit\CustomerSpecificPricing\Model\Reminder\Mailer;
use Magento\Framework\App\Area;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Mail\Template\TransportBuilderFactory;
use Magento\Framework\Mail\TransportInterface;
use Magento\Framework\Translate\Inline\StateInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class MailerTest extends TestCase
{
    private const SUMMARY = [
        'counts' => ['manual' => 3, 'external' => 2, 'shared' => 1, 'total' => 6],
        'as_of' => '2026-12-26 08:15:00',
        'cutoff' => '2027-01-02 08:15:00',
        'earliest' => '2026-12-26 09:00:00',
        'source' => 'internal-source-code',
        'customer' => 'buyer@example.com',
        'sku' => 'private-item-code',
        'amount' => '17.50',
    ];

    #[DataProvider('outcomes')]
    public function testWebsiteScopedMailSendsOnlySummaryAndRestoresInlineState(
        bool $inlineWasEnabled,
        ?string $failure
    ): void {
        $inlineEnabled = $inlineWasEnabled;
        $inline = $this->createStub(StateInterface::class);
        $inline->method('isEnabled')->willReturnCallback(static function () use (&$inlineEnabled): bool {
            return $inlineEnabled;
        });
        $inline->method('disable')->willReturnCallback(static function () use (&$inlineEnabled): void {
            $inlineEnabled = false;
        });
        $inline->method('enable')->willReturnCallback(static function () use (&$inlineEnabled): void {
            $inlineEnabled = true;
        });

        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn('12');
        $website = $this->createStub(Website::class);
        $website->method('getName')->willReturn('München & <North>');
        $website->method('getDefaultStore')->willReturn($store);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->expects(self::once())->method('getWebsite')->with(4)->willReturn($website);

        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($failure === 'build' ? self::never() : self::once())->method('sendMessage')
            ->willReturnCallback(static function () use ($failure, $inlineWasEnabled, &$inlineEnabled): void {
                $inlineEnabled = !$inlineWasEnabled;
                if ($failure === 'send') {
                    throw new RuntimeException('Transport failed.');
                }
            });

        $builder = $this->createMock(TransportBuilder::class);
        $builder->expects(self::once())->method('setTemplateIdentifier')
            ->with('kramkit_customer_pricing_price_expirations')->willReturnSelf();
        $builder->expects(self::once())->method('setTemplateOptions')
            ->with(['area' => Area::AREA_FRONTEND, 'store' => 12])->willReturnSelf();
        $builder->expects(self::once())->method('setTemplateVars')
            ->with([
                'website_name' => 'München & <North>',
                'days' => 7,
                'as_of' => self::SUMMARY['as_of'],
                'cutoff' => self::SUMMARY['cutoff'],
                'earliest' => self::SUMMARY['earliest'],
                'manual_count' => 3,
                'external_count' => 2,
                'shared_count' => 1,
                'total_count' => 6,
            ])->willReturnSelf();
        $builder->expects(self::once())->method('setFromByScope')->with('general', 12)->willReturnSelf();
        $builder->expects(self::once())->method('addTo')->with('pricing@example.com')->willReturnSelf();
        $builder->expects(self::once())->method('getTransport')
            ->willReturnCallback(static function () use ($transport, $failure, &$inlineEnabled): TransportInterface {
                self::assertFalse($inlineEnabled);
                if ($failure === 'build') {
                    throw new RuntimeException('Template failed.');
                }
                return $transport;
            });

        $factory = $this->createMock(TransportBuilderFactory::class);
        $factory->expects(self::once())->method('create')->willReturn($builder);
        $mailer = new Mailer($storeManager, $factory, $inline);

        if ($failure !== null) {
            $this->expectException(RuntimeException::class);
        }
        try {
            $mailer->send(4, 'pricing@example.com', 7, self::SUMMARY);
        } finally {
            self::assertSame($inlineWasEnabled, $inlineEnabled);
        }
    }

    public static function outcomes(): iterable
    {
        yield 'enabled and sent' => [true, null];
        yield 'disabled and sent' => [false, null];
        yield 'failed to build' => [true, 'build'];
        yield 'failed to send' => [false, 'send'];
    }

    public function testUnsafeRecipientDoesNotReachTheStoreOrMailTransport(): void
    {
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->expects(self::never())->method('getWebsite');
        $factory = $this->createMock(TransportBuilderFactory::class);
        $factory->expects(self::never())->method('create');

        $mailer = new Mailer($storeManager, $factory, $this->createStub(StateInterface::class));

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessageMatches('/\AEnter a single email address for the price expiration digest\.\z/');
        $mailer->send(4, "pricing@example.com\r\nBcc: buyer@example.com", 7, self::SUMMARY);
    }

    public function testRegisteredEmailEscapesTheWebsiteNameAndUsesAPlainAdminMenuPath(): void
    {
        $module = dirname(__DIR__, 3);
        $registration = simplexml_load_file($module . '/etc/email_templates.xml');
        $template = $registration->xpath('//template[@id="kramkit_customer_pricing_price_expirations"]')[0];
        self::assertSame('frontend', (string)$template['area']);
        $body = file_get_contents($module . '/view/frontend/email/' . (string)$template['file']);

        self::assertStringContainsString('{{var website_name|escape}}', $body);
        self::assertStringContainsString('Catalog > Price Expirations', $body);
        self::assertStringNotContainsString('href=', $body);
        self::assertStringNotContainsString('|raw', $body);
    }
}
