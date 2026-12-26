<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Plugin;

use KramKit\CustomerSpecificPricing\Model\Reminder\Settings;
use Magento\Config\Model\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

/** Validate the combined website settings before Magento deletes overrides or saves any fields. */
class ReminderConfig
{
    public function __construct(private readonly ScopeConfigInterface $config)
    {
    }

    public function beforeSave(Config $subject): void
    {
        if ($subject->getData('section') !== 'kramkit_customer_pricing' || $subject->getData('store')) {
            return;
        }
        $fields = $subject->getData('groups')['reminder']['fields'] ?? [];
        if (!$fields || !is_array($fields)) {
            return;
        }
        $website = $subject->getData('website');
        $value = function (string $key) use ($website, $fields): mixed {
            $field = $fields[$key] ?? null;
            $inherit = !empty($field['inherit']);
            if (!$inherit && is_array($field)) {
                return $field['value'] ?? null;
            }
            $path = 'kramkit_customer_pricing/reminder/' . $key;
            return $website && !$inherit
                ? $this->config->getValue($path, ScopeInterface::SCOPE_WEBSITE, $website)
                : $this->config->getValue($path);
        };
        if (in_array($value('enabled'), [1, '1', true], true)) {
            Settings::validate($value('recipient'), $value('days'), $value('hour'));
        }
    }
}
