<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Reminder;

use KramKit\CustomerSpecificPricing\Model\Reminder\Config\Days;
use KramKit\CustomerSpecificPricing\Model\Reminder\Config\Hour;
use KramKit\CustomerSpecificPricing\Model\Reminder\Config\RecipientAddress;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\ScopeInterface;

class Settings
{
    private const PATH = 'kramkit_customer_pricing/reminder/';

    public function __construct(private readonly ScopeConfigInterface $scopeConfig)
    {
    }

    /** @return array{recipient: string, days: int, hour: int}|null */
    public function get(int $websiteId): ?array
    {
        if ($websiteId <= 0 || !in_array($this->value('enabled', $websiteId), [1, '1', true], true)) {
            return null;
        }

        return self::validate(
            $this->value('recipient', $websiteId),
            $this->value('days', $websiteId),
            $this->value('hour', $websiteId)
        );
    }

    /** @return array{recipient: string, days: int, hour: int} */
    public static function validate(mixed $recipient, mixed $days, mixed $hour): array
    {
        $recipient = RecipientAddress::normalize($recipient);
        $days = self::integer($days);
        $hour = self::integer($hour);

        if ($recipient === null || $recipient === '' || !in_array($days, Days::VALUES, true)
            || $hour === null || $hour < 0 || $hour > Hour::LAST
        ) {
            throw new LocalizedException(
                __('Check the recipient email, look-ahead window, and delivery hour for the price expiration digest.')
            );
        }

        return ['recipient' => $recipient, 'days' => $days, 'hour' => $hour];
    }

    private function value(string $field, int $websiteId): mixed
    {
        return $this->scopeConfig->getValue(self::PATH . $field, ScopeInterface::SCOPE_WEBSITE, $websiteId);
    }

    private static function integer(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int)$value : null;
    }
}
