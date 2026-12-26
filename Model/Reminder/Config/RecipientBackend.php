<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Reminder\Config;

use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;

class RecipientBackend extends Value
{
    public function beforeSave(): static
    {
        $recipient = RecipientAddress::normalize($this->getValue());
        if ($recipient === null) {
            throw new LocalizedException(__('Enter a single email address for the price expiration digest.'));
        }

        $this->setValue($recipient);
        return parent::beforeSave();
    }
}
