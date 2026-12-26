<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Reminder\Config;

final class RecipientAddress
{
    public static function normalize(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $address = trim($value, ' ');
        if ($address === '') {
            return '';
        }

        if (preg_match('/[\x00-\x20\x7f-\xff"]/', $address) || !filter_var($address, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        return $address;
    }
}
