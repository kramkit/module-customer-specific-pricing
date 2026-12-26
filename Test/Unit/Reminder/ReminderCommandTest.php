<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Reminder;

use KramKit\CustomerSpecificPricing\Console\Command\ReminderCommand;
use KramKit\CustomerSpecificPricing\Model\Reminder\Digest;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Throwable;

final class ReminderCommandTest extends TestCase
{
    public function testPreviewOnlyOutputsDigestMetadata(): void
    {
        $preview = [
            'website_id' => 4,
            'enabled' => true,
            'status' => 'due',
            'counts' => ['manual' => 2, 'external' => 1, 'shared' => 1, 'total' => 4],
        ];
        $digest = $this->createMock(Digest::class);
        $digest->expects(self::once())->method('preview')->with(4)->willReturn($preview);
        $digest->expects(self::never())->method('dispatch');

        $command = new CommandTester(new ReminderCommand($digest));

        self::assertSame(Command::SUCCESS, $command->execute(['--website' => '4']));
        self::assertSame($preview, json_decode($command->getDisplay(), true, 512, JSON_THROW_ON_ERROR));
    }

    #[DataProvider('invalidWebsiteOptions')]
    public function testInvalidWebsiteOptionDoesNotCallTheDigest(array $input): void
    {
        $digest = $this->createMock(Digest::class);
        $digest->expects(self::never())->method('preview');
        $digest->expects(self::never())->method('dispatch');
        $command = new CommandTester(new ReminderCommand($digest));

        self::assertSame(Command::INVALID, $command->execute($input));
        self::assertSame("Enter a valid positive website ID.\n", $command->getDisplay());
    }

    public static function invalidWebsiteOptions(): iterable
    {
        yield 'missing' => [[]];
        yield 'admin' => [['--website' => '0']];
        yield 'fraction' => [['--website' => '4.5']];
        yield 'above Magento website ID range' => [['--website' => '65536']];
    }

    #[DataProvider('previewFailures')]
    public function testPreviewFailuresHideInternalErrorDetails(Throwable $failure, int $status, string $message): void
    {
        $digest = $this->createMock(Digest::class);
        $digest->expects(self::once())->method('preview')->with(4)->willThrowException($failure);
        $digest->expects(self::never())->method('dispatch');
        $command = new CommandTester(new ReminderCommand($digest));

        self::assertSame($status, $command->execute(['--website' => '4']));
        self::assertSame($message . "\n", $command->getDisplay());
    }

    public static function previewFailures(): iterable
    {
        yield 'website configuration' => [
            new LocalizedException(new Phrase('Address is internal@example.com.')),
            Command::INVALID,
            'Check the website and its expiration reminder settings.',
        ];
        yield 'database' => [
            new RuntimeException('SQL contains private data.'),
            Command::FAILURE,
            'The expiration reminder preview failed.',
        ];
    }
}
