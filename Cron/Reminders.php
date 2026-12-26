<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Cron;

use KramKit\CustomerSpecificPricing\Model\Reminder\Digest;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Reminders
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly Digest $digest,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        foreach ($this->stores->getWebsites() as $website) {
            $id = (int)$website->getId();
            if ($id <= 0) {
                continue;
            }
            try {
                $this->digest->dispatch($id);
            } catch (\Throwable) {
                // Mail transport exceptions can contain recipients and message bodies.
                $this->logger->error('Customer price expiration reminder failed for website {website_id}.', [
                    'website_id' => $id,
                ]);
            }
        }
    }
}
