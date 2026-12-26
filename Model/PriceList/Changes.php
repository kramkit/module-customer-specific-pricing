<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\PriceList;

use InvalidArgumentException;

class Changes
{
    private const FIELDS = ['sku', 'min_qty', 'price_type', 'price_value', 'starts_at', 'ends_at', 'reference'];

    /**
     * Compare complete lists. A row is identified by exact SKU, minimum quantity and inclusive start.
     * Risk is conservative for existing prices. Removing a row, shortening its end or changing its type
     * can expose a higher fallback price. Added rows have no previous list price to compare.
     */
    public function compare(array $previousCustomers, array $previousRows, array $customers, array $rows): array
    {
        $previousCustomers = array_values(array_unique(array_map('intval', $previousCustomers)));
        $customers = array_values(array_unique(array_map('intval', $customers)));
        $addedCustomers = array_values(array_diff($customers, $previousCustomers));
        $removedCustomers = array_values(array_diff($previousCustomers, $customers));
        sort($addedCustomers, SORT_NUMERIC);
        sort($removedCustomers, SORT_NUMERIC);

        $before = $this->index($previousRows);
        $after = $this->index($rows);
        $result = [
            'added_customers' => $addedCustomers,
            'removed_customers' => $removedCustomers,
            'added_rows' => 0,
            'removed_rows' => 0,
            'changed_rows' => 0,
            'higher_rows' => 0,
            'details' => []
        ];

        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $key) {
            $old = $before[$key] ?? null;
            $new = $after[$key] ?? null;
            if ($old === $new) {
                continue;
            }
            if ($old === null) {
                $kind = 'added';
                $risk = false;
            } elseif ($new === null) {
                $kind = 'removed';
                $risk = true;
            } else {
                $kind = 'changed';
                $risk = $this->couldRise($old, $new);
            }
            ++$result[$kind . '_rows'];
            if ($risk) {
                ++$result['higher_rows'];
            }
            $identity = $new ?? $old;
            $result['details'][] = [
                'sku' => $identity['sku'],
                'min_qty' => $identity['min_qty'],
                'starts_at' => $identity['starts_at'],
                'before' => $old,
                'after' => $new,
                'kind' => $kind,
                'risk' => $risk
            ];
        }
        return $result;
    }

    /** Ignore database IDs and other metadata. Decimal values are stored with four decimal places. */
    private function index(array $rows): array
    {
        $indexed = [];
        foreach ($rows as $row) {
            $normalized = array_intersect_key($row, array_flip(self::FIELDS));
            $normalized = array_replace(array_fill_keys(self::FIELDS, null), $normalized);
            $normalized['min_qty'] = $this->decimal($normalized['min_qty']);
            $normalized['price_value'] = $this->decimal($normalized['price_value']);
            foreach (['starts_at', 'ends_at', 'reference'] as $field) {
                if ($normalized[$field] === '') {
                    $normalized[$field] = null;
                }
            }
            $key = serialize([$normalized['sku'], $normalized['min_qty'], $normalized['starts_at']]);
            if (isset($indexed[$key])) {
                throw new InvalidArgumentException('Duplicate price list row identity.');
            }
            $indexed[$key] = $normalized;
        }
        return $indexed;
    }

    private function decimal(mixed $value): string
    {
        if ((!is_string($value) && !is_int($value))
            || !preg_match('/\A([0-9]{1,8})(?:\.([0-9]{1,4}))?\z/', (string) $value, $parts)
        ) {
            throw new InvalidArgumentException('Invalid price list decimal.');
        }
        return (int) $parts[1] . '.' . str_pad($parts[2] ?? '', 4, '0');
    }

    private function couldRise(array $old, array $new): bool
    {
        if (($new['ends_at'] !== null && ($old['ends_at'] === null || $new['ends_at'] < $old['ends_at']))
            || $old['price_type'] !== $new['price_type']
        ) {
            return true;
        }
        // Compare canonical decimals without floating-point rounding.
        $oldValue = (int) str_replace('.', '', $old['price_value']);
        $newValue = (int) str_replace('.', '', $new['price_value']);
        return $old['price_type'] === 'percent' ? $newValue < $oldValue : $newValue > $oldValue;
    }
}
