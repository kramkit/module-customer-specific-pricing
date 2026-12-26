<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Reminder;

use KramKit\CustomerSpecificPricing\Model\Agreement\ExpirationQueue;
use KramKit\CustomerSpecificPricing\Model\Reminder\Digest;
use KramKit\CustomerSpecificPricing\Model\Reminder\Ledger;
use KramKit\CustomerSpecificPricing\Model\Reminder\Mailer;
use KramKit\CustomerSpecificPricing\Model\Reminder\Settings;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DigestTest extends TestCase
{
    private const WEBSITE = 4;
    private const STORE = 12;
    private const RECIPIENT = 'internal@example.com';
    private const SUMMARY = [
        'counts' => ['manual' => 2, 'external' => 3, 'shared' => 1, 'total' => 6],
        'as_of' => '2026-12-26 08:15:00',
        'cutoff' => '2027-01-25 08:15:00',
        'earliest' => '2026-12-26 09:00:00',
    ];
    private const LAST_ATTEMPT = [
        'delivery_day' => '9999-12-31',
        'started_at' => '9999-12-31 08:15:00',
        'status' => 'failed',
        'row_count' => 3,
    ];

    #[DataProvider('deliveryOutcomes')]
    public function testDeliveryRequiresAnAtomicClaimAndRecordsTheTransportOutcome(
        bool $claimed,
        bool $fails,
        string $expectedStatus,
        array $expectedEvents
    ): void {
        $events = [];
        $snapshot = null;
        $failure = new RuntimeException('Transport did not confirm delivery.');
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturn(false);

        $queue = $this->createMock(ExpirationQueue::class);
        $queue->expects(self::once())->method('summary')->with(self::WEBSITE, 30, true, self::isInt())
            ->willReturnCallback(static function (int $site, int $days, bool $shared, int $at) use (&$snapshot): array {
                $snapshot = $at;
                return self::SUMMARY;
            });

        $ledger = $this->createMock(Ledger::class);
        $ledger->expects(self::once())->method('latest')->with(self::WEBSITE)->willReturn(null);
        $ledger->expects(self::once())->method('claim')->with(self::WEBSITE, self::isInt(), 6)
            ->willReturnCallback(static function (int $site, int $at) use ($claimed, &$events, &$snapshot): bool {
                self::assertSame($snapshot, $at);
                $events[] = 'claim';
                return $claimed;
            });
        $ledger->expects($claimed ? self::once() : self::never())->method('finish')
            ->with(self::WEBSITE, self::isInt(), !$fails)
            ->willReturnCallback(static function (int $site, int $at) use (&$events, &$snapshot): void {
                self::assertSame($snapshot, $at);
                $events[] = 'finish';
            });

        $mailer = $this->createMock(Mailer::class);
        $mailer->expects($claimed ? self::once() : self::never())->method('send')
            ->with(self::WEBSITE, self::RECIPIENT, 30, self::SUMMARY)
            ->willReturnCallback(static function () use ($fails, $failure, &$events): void {
                $events[] = 'send';
                if ($fails) {
                    throw $failure;
                }
            });

        $digest = new Digest($this->stores(true), $this->settings(true), $config, $queue, $ledger, $mailer);
        try {
            $status = $digest->dispatch(self::WEBSITE);
            self::assertFalse($fails, 'A transport failure must reach the cron error handler.');
            self::assertSame($expectedStatus, $status);
        } catch (RuntimeException $thrown) {
            self::assertTrue($fails);
            self::assertSame($failure, $thrown);
        }
        self::assertSame($expectedEvents, $events);
    }

    public static function deliveryOutcomes(): iterable
    {
        yield 'submitted' => [true, false, 'submitted', ['claim', 'send', 'finish']];
        yield 'lost competing claim' => [false, false, 'already_attempted', ['claim']];
        yield 'failed transport' => [true, true, '', ['claim', 'send', 'finish']];
    }

    #[DataProvider('unavailableMail')]
    public function testUnavailableMailSkipsQueueAndClaim(?bool $active, ?int $smtpDisabledAt, int $checks): void
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->expects(self::exactly($checks))->method('isSetFlag')
            ->willReturnCallback(static function (string $path, string $scope, ?int $store = null) use (
                $smtpDisabledAt
            ): bool {
                self::assertSame('system/smtp/disable', $path);
                self::assertSame(ScopeInterface::SCOPE_STORE, $scope);
                return ($store ?? 0) === $smtpDisabledAt;
            });

        $queue = $this->createMock(ExpirationQueue::class);
        $queue->expects(self::never())->method('summary');
        $ledger = $this->createMock(Ledger::class);
        $ledger->expects(self::once())->method('latest')->with(self::WEBSITE)->willReturn(null);
        $ledger->expects(self::never())->method('claim');
        $mailer = $this->createMock(Mailer::class);
        $mailer->expects(self::never())->method('send');

        $digest = new Digest($this->stores($active), $this->settings(true), $config, $queue, $ledger, $mailer);
        self::assertSame('mail_disabled', $digest->dispatch(self::WEBSITE));
    }

    public static function unavailableMail(): iterable
    {
        yield 'missing default store' => [null, null, 0];
        yield 'inactive default store' => [false, null, 0];
        yield 'disabled in website default store' => [true, self::STORE, 1];
        yield 'disabled in current store' => [true, 0, 2];
    }

    #[DataProvider('skipStates')]
    public function testDisabledEmptyAndPreviouslyAttemptedDigestsDoNotClaimDelivery(
        bool $enabled,
        ?array $previousAttempt,
        string $expectedStatus
    ): void {
        $ledger = $this->createMock(Ledger::class);
        $ledger->expects($enabled ? self::once() : self::never())->method('latest')
            ->with(self::WEBSITE)->willReturn($previousAttempt);
        $ledger->expects(self::never())->method('claim');

        $queue = $this->createMock(ExpirationQueue::class);
        $queue->expects($expectedStatus === 'empty' ? self::once() : self::never())->method('summary')
            ->willReturn([
                'counts' => ['manual' => 0, 'external' => 0, 'shared' => 0, 'total' => 0],
                'earliest' => null,
            ] + self::SUMMARY);
        $mailer = $this->createMock(Mailer::class);
        $mailer->expects(self::never())->method('send');
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturn(false);

        $digest = new Digest($this->stores(true), $this->settings($enabled), $config, $queue, $ledger, $mailer);
        self::assertSame($expectedStatus, $digest->dispatch(self::WEBSITE));
    }

    public static function skipStates(): iterable
    {
        yield 'disabled' => [false, null, 'disabled'];
        yield 'empty' => [true, null, 'empty'];
        yield 'previous attempt after clock rollback' => [true, self::LAST_ATTEMPT, 'already_attempted'];
    }

    public function testPreviewReturnsAggregateAndAttemptMetadataWithoutClaimingOrSending(): void
    {
        $ledger = $this->createMock(Ledger::class);
        $ledger->expects(self::once())->method('latest')->with(self::WEBSITE)->willReturn(self::LAST_ATTEMPT);
        $ledger->expects(self::never())->method('claim');
        $ledger->expects(self::never())->method('finish');
        $queue = $this->createMock(ExpirationQueue::class);
        $queue->expects(self::once())->method('summary')->with(self::WEBSITE, 30, true, self::isInt())
            ->willReturn(self::SUMMARY);
        $mailer = $this->createMock(Mailer::class);
        $mailer->expects(self::never())->method('send');

        $digest = new Digest(
            $this->stores(true),
            $this->settings(true),
            $this->createStub(ScopeConfigInterface::class),
            $queue,
            $ledger,
            $mailer
        );
        self::assertSame([
            'website_id' => self::WEBSITE,
            'enabled' => true,
            'last_attempt' => self::LAST_ATTEMPT,
            'status' => 'already_attempted',
            'hour_utc' => 0,
            'days' => 30,
        ] + self::SUMMARY, $digest->preview(self::WEBSITE));
    }

    private function stores(?bool $active): StoreManagerInterface
    {
        $store = null;
        if ($active !== null) {
            $store = $this->createStub(Store::class);
            $store->method('getId')->willReturn(self::STORE);
            $store->method('isActive')->willReturn($active);
        }
        $website = $this->createStub(Website::class);
        $website->method('getId')->willReturn(self::WEBSITE);
        $website->method('getDefaultStore')->willReturn($store);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getWebsite')->willReturn($website);
        return $stores;
    }

    private function settings(bool $enabled): Settings
    {
        $settings = $this->createStub(Settings::class);
        $settings->method('get')->willReturn($enabled ? ['recipient' => self::RECIPIENT, 'days' => 30, 'hour' => 0] : null);
        return $settings;
    }
}
