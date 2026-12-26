<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Reminder;

use KramKit\CustomerSpecificPricing\Cron\Reminders;
use KramKit\CustomerSpecificPricing\Model\Reminder\Digest;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

final class CronTest extends TestCase
{
    public function testOneWebsiteFailureDoesNotStopTheNextWebsiteOrLogPrivateData(): void
    {
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->expects(self::once())->method('getWebsites')->willReturn([
            $this->website(0),
            $this->website(4),
            $this->website(8),
        ]);

        $visited = [];
        $digest = $this->createMock(Digest::class);
        $digest->expects(self::exactly(2))->method('dispatch')
            ->willReturnCallback(static function (int $id) use (&$visited): string {
                $visited[] = $id;
                if ($id === 4) {
                    throw new RuntimeException('Mail to internal@example.com for private SKU expired.');
                }
                return 'submitted';
            });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            'Customer price expiration reminder failed for website {website_id}.',
            ['website_id' => 4]
        );

        (new Reminders($stores, $digest, $logger))->execute();

        self::assertSame([4, 8], $visited);
    }

    private function website(int $id): WebsiteInterface
    {
        $website = $this->createStub(WebsiteInterface::class);
        $website->method('getId')->willReturn($id);
        return $website;
    }
}
