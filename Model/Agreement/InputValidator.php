<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Agreement;

use DateTimeImmutable;
use DateTimeZone;
use Magento\Framework\Exception\LocalizedException;

class InputValidator
{
    private const MAX_WEBSITE_ID = 65535;
    private const MAX_ENTITY_ID = 4294967295;
    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /** Validate and normalize fields stored by the agreement manager. */
    public function validate(array $input): array
    {
        $websiteId = $this->validateId($input['website_id'] ?? null, 'website_id');
        $customerId = $this->validateId($input['customer_id'] ?? null, 'customer_id');
        $sku = $this->validateSku($input['sku'] ?? null);
        $currencyCode = $input['currency_code'] ?? null;
        if (!is_string($currencyCode) || !preg_match('/\A[A-Z]{3}\z/', $currencyCode)) {
            throw new LocalizedException(__('Enter a three-letter uppercase currency code.'));
        }

        $priceType = $input['price_type'] ?? null;
        if (!in_array($priceType, ['fixed', 'percent'], true)) {
            throw new LocalizedException(__('Enter fixed or percent for the price type.'));
        }

        $minQty = $this->validateDecimal($input['min_qty'] ?? '1', 'min_qty');
        $priceValue = $this->validateDecimal($input['price_value'] ?? null, 'price_value');
        if ($priceType === 'percent' && (int) $priceValue >= 100) {
            throw new LocalizedException(__('A percentage discount must be less than 100.'));
        }

        $startsAt = $this->validateDate($input['starts_at'] ?? null, 'starts_at');
        $endsAt = $this->validateDate($input['ends_at'] ?? null, 'ends_at');
        if ($startsAt !== null && $endsAt !== null && $endsAt <= $startsAt) {
            throw new LocalizedException(__('The agreement end time must be later than its start time.'));
        }

        $reference = $input['reference'] ?? null;
        if ($reference !== null && !$this->isValidText($reference)) {
            throw new LocalizedException(__('The agreement reference must contain at most 64 characters.'));
        }

        return [
            'website_id' => $websiteId,
            'customer_id' => $customerId,
            'sku' => $sku,
            'currency_code' => $currencyCode,
            'min_qty' => $minQty,
            'price_type' => $priceType,
            'price_value' => $priceValue,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'reference' => $reference === '' ? null : $reference
        ];
    }

    public function validateId(mixed $value, string $field): int
    {
        $limit = $field === 'website_id' ? self::MAX_WEBSITE_ID : self::MAX_ENTITY_ID;
        if ((!is_int($value) && !is_string($value))
            || !preg_match('/\A[1-9][0-9]{0,9}\z/', (string) $value)
            || (int) $value > $limit
        ) {
            throw new LocalizedException(__('Enter a valid positive ID for %1.', $field));
        }

        return (int) $value;
    }

    public function validateActor(int $actorId): void
    {
        if ($actorId < 0 || $actorId > self::MAX_ENTITY_ID) {
            throw new LocalizedException(__('Enter a valid agreement actor ID.'));
        }
    }

    public function validateSku(mixed $value): string
    {
        if ($value === '' || !$this->isValidText($value)) {
            throw new LocalizedException(__('Enter an exact product SKU of at most 64 characters.'));
        }

        return $value;
    }

    private function isValidText(mixed $value): bool
    {
        return is_string($value) && mb_check_encoding($value, 'UTF-8') && mb_strlen($value, 'UTF-8') <= 64;
    }

    private function validateDecimal(mixed $value, string $field): string
    {
        if ((!is_int($value) && !is_string($value))
            || !preg_match('/\A([0-9]{1,8})(?:\.([0-9]{1,4}))?\z/', (string) $value, $parts)
        ) {
            throw new LocalizedException(
                __('Enter %1 with up to eight whole digits and four decimal places.', $field)
            );
        }

        $decimal = (int) $parts[1] . '.' . str_pad($parts[2] ?? '', 4, '0');
        if ($decimal === '0.0000') {
            throw new LocalizedException(__('Enter a positive value for %1.', $field));
        }

        return $decimal;
    }

    private function validateDate(mixed $value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_string($value)
            && preg_match('/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/', $value)
        ) {
            $date = DateTimeImmutable::createFromFormat('!' . self::DATETIME_FORMAT, $value, new DateTimeZone('UTC'));
            if ($date && $date->format(self::DATETIME_FORMAT) === $value) {
                return $value;
            }
        }

        throw new LocalizedException(
            __('Enter %1 as a UTC date and time in YYYY-MM-DD HH:MM:SS format.', $field)
        );
    }
}
