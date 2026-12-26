<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Reminder;

use KramKit\CustomerSpecificPricing\Model\Agreement\ExpirationQueue;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class Digest
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly Settings $settings,
        private readonly ScopeConfigInterface $config,
        private readonly ExpirationQueue $queue,
        private readonly Ledger $ledger,
        private readonly Mailer $mailer
    ) {
    }

    /** This read-only diagnostic deliberately omits the destination address and all commercial terms. */
    public function preview(int $websiteId): array
    {
        if ($websiteId < 1 || (int)$this->stores->getWebsite($websiteId)->getId() !== $websiteId) {
            throw new LocalizedException(__('Choose an existing website.'));
        }
        $settings = $this->settings->get($websiteId);
        $now = time();
        $last = $this->ledger->latest($websiteId);
        $data = ['website_id' => $websiteId, 'enabled' => $settings !== null, 'last_attempt' => $last];
        if (!$settings) {
            return $data + ['status' => 'disabled'];
        }
        $summary = $this->queue->summary($websiteId, $settings['days'], true, $now);
        $status = match (true) {
            ($last['delivery_day'] ?? '') >= gmdate('Y-m-d', $now) => 'already_attempted',
            (int)gmdate('G', $now) < $settings['hour'] => 'scheduled',
            !$this->canSend($websiteId) => 'mail_disabled',
            !$summary['counts']['total'] => 'empty',
            default => 'due',
        };
        return $data + ['status' => $status, 'hour_utc' => $settings['hour'], 'days' => $settings['days']] + $summary;
    }

    public function dispatch(int $websiteId): string
    {
        $settings = $this->settings->get($websiteId);
        if (!$settings) {
            return 'disabled';
        }
        $now = time();
        if ((int)gmdate('G', $now) < $settings['hour']) {
            return 'scheduled';
        }
        if (($this->ledger->latest($websiteId)['delivery_day'] ?? '') >= gmdate('Y-m-d', $now)) {
            return 'already_attempted';
        }
        if (!$this->canSend($websiteId)) {
            return 'mail_disabled';
        }
        $summary = $this->queue->summary($websiteId, $settings['days'], true, $now);
        if (!$summary['counts']['total']) {
            return 'empty';
        }
        if (!$this->ledger->claim($websiteId, $now, $summary['counts']['total'])) {
            return 'already_attempted';
        }

        try {
            $this->mailer->send($websiteId, $settings['recipient'], $settings['days'], $summary);
        } catch (\Throwable $failure) {
            // A timeout can also mean that a transport accepted the message. Avoid an automatic duplicate.
            $this->ledger->finish($websiteId, $now, false);
            throw $failure;
        }
        $this->ledger->finish($websiteId, $now, true);
        return 'submitted';
    }

    private function canSend(int $websiteId): bool
    {
        $store = $this->stores->getWebsite($websiteId)->getDefaultStore();
        return $store && $store->isActive()
            && !$this->config->isSetFlag('system/smtp/disable', ScopeInterface::SCOPE_STORE, (int)$store->getId())
            && !$this->config->isSetFlag('system/smtp/disable', ScopeInterface::SCOPE_STORE);
    }
}
