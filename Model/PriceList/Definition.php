<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\PriceList;

use KramKit\CustomerSpecificPricing\Model\Agreement\InputValidator;
use Magento\Framework\Exception\LocalizedException;

class Definition
{
    private const MAX_BYTES = 1048576;
    private const MAX_ROWS = 1000;
    private const HEADERS = ['sku', 'min_qty', 'price_type', 'price_value', 'starts_at', 'ends_at', 'reference'];

    public function __construct(private readonly InputValidator $validator)
    {
    }

    /** Normalize a complete replacement definition. Dates are UTC and periods are half-open. */
    public function normalize(array $input): array
    {
        $websiteId = $this->validator->validateId($input['website_id'] ?? null, 'website_id');
        $code = $input['code'] ?? null;
        if (!is_string($code) || !preg_match('/\A[a-z0-9][a-z0-9_-]{0,31}\z/', $code)) {
            throw new LocalizedException(__('Enter a lowercase price list code of up to 32 letters, digits, underscores or hyphens.'));
        }
        $name = $input['name'] ?? null;
        if (!is_string($name) || !mb_check_encoding($name, 'UTF-8') || preg_match('/\p{Cc}/u', $name)) {
            throw new LocalizedException(__('Enter a valid price list name.'));
        }
        $name = preg_replace('/\A\s+|\s+\z/u', '', $name);
        if ($name === '' || mb_strlen($name, 'UTF-8') > 80) {
            throw new LocalizedException(__('Enter a price list name of up to 80 characters.'));
        }
        $currency = $input['currency_code'] ?? null;
        if (!is_string($currency) || !preg_match('/\A[A-Z]{3}\z/', $currency)) {
            throw new LocalizedException(__('Enter a three-letter uppercase currency code.'));
        }
        $previousId = $input['previous_id'] ?? 0;
        if ($previousId !== 0 && $previousId !== '0') {
            $previousId = $this->validator->validateId($previousId, 'previous_id');
        } else {
            $previousId = 0;
        }
        $customerIds = $input['customer_ids'] ?? null;
        if (!is_array($customerIds) || count($customerIds) < 1 || count($customerIds) > 500) {
            throw new LocalizedException(__('Select between 1 and 500 distinct customers.'));
        }
        $customers = [];
        foreach ($customerIds as $id) {
            $id = $this->validator->validateId($id, 'customer_id');
            if (isset($customers[$id])) {
                throw new LocalizedException(__('Select each customer only once.'));
            }
            $customers[$id] = $id;
        }
        sort($customers, SORT_NUMERIC);

        $rows = $this->parseCsv($input['csv'] ?? null, $websiteId, $currency);
        return [
            'website_id' => $websiteId,
            'code' => $code,
            'name' => $name,
            'currency_code' => $currency,
            'previous_id' => $previousId,
            'customer_ids' => $customers,
            'rows' => $rows
        ];
    }

    /** The CSV is deliberately limited to one physical line per record. */
    private function parseCsv(mixed $csv, int $websiteId, string $currency): array
    {
        if (!is_string($csv) || strlen($csv) > self::MAX_BYTES) {
            throw new LocalizedException(__('Provide valid UTF-8 CSV of at most 1 MiB.'));
        }
        if (str_starts_with($csv, "\xEF\xBB\xBF")) {
            $csv = substr($csv, 3);
        }
        $lines = preg_split('/\r\n|\n|\r/', $csv, self::MAX_ROWS + 3);
        if (end($lines) === '') {
            array_pop($lines);
        }
        if (!$lines || CsvLine::parse($lines[0], 1) !== self::HEADERS) {
            throw new LocalizedException(__('Row 1: use the exact documented CSV headers in order.'));
        }
        if (count($lines) < 2 || count($lines) > self::MAX_ROWS + 1) {
            throw new LocalizedException(__('The CSV must contain between 1 and 1000 data rows.'));
        }
        $rows = [];
        $periods = [];
        foreach (array_slice($lines, 1) as $index => $line) {
            $number = $index + 2;
            $cells = CsvLine::parse($line, $number);
            if (count($cells) !== count(self::HEADERS)) {
                throw new LocalizedException(__('Row %1: the number of fields must match the header.', $number));
            }
            $row = array_combine(self::HEADERS, $cells);
            foreach ($row as $field => $value) {
                if ($field !== 'sku') {
                    $row[$field] = trim($value);
                }
            }
            foreach (['sku', 'reference'] as $field) {
                // Spreadsheet applications may interpret leading whitespace followed by a formula.
                if (preg_match('/\A\s*[=+@\-]/u', $row[$field])) {
                    throw new LocalizedException(__('Row %1: %2 must not begin with a spreadsheet formula prefix.', $number, $field));
                }
            }
            $row['min_qty'] = $row['min_qty'] === '' ? '1' : $row['min_qty'];
            try {
                $validated = $this->validator->validate($row + [
                    'website_id' => $websiteId,
                    'customer_id' => 1,
                    'currency_code' => $currency
                ]);
            } catch (LocalizedException $exception) {
                throw new LocalizedException(__('Row %1: %2', $number, $exception->getMessage()));
            }
            $row = array_intersect_key($validated, array_flip(self::HEADERS));
            $row = array_replace(array_fill_keys(self::HEADERS, null), $row);
            $key = serialize([$row['sku'], $row['min_qty']]);
            $periods[$key][] = ['start' => $row['starts_at'], 'end' => $row['ends_at'], 'number' => $number];
            $rows[] = $row;
        }

        foreach ($periods as $group) {
            // Null starts and ends represent negative and positive infinity respectively.
            usort($group, static fn(array $a, array $b): int => strcmp($a['start'] ?? '', $b['start'] ?? ''));
            $previous = null;
            foreach ($group as $period) {
                if ($previous !== null && ($previous['end'] === null || $period['start'] === null
                    || $period['start'] < $previous['end'])
                ) {
                    throw new LocalizedException(
                        __('Rows %1 and %2 overlap for the same SKU and minimum quantity.', $previous['number'], $period['number'])
                    );
                }
                $previous = $period;
            }
        }
        return $rows;
    }
}
