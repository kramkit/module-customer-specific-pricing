<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\QuickOrder;

use KramKit\CustomerSpecificPricing\Model\PriceBook\Schedule;
use Magento\Framework\Exception\LocalizedException;

/** Parses a buyer order sheet without looking up products. */
class Sheet
{
    public const MAX_BYTES = 32768;
    public const MAX_LINES = 50;

    /** Quote every cell when rebuilding an editable sheet. */
    public static function row(string $sku, string $quantity, ?string $parentSku = null): string
    {
        $fields = $parentSku === null ? [$sku, $quantity] : [$sku, $quantity, $parentSku];
        return '"' . implode('","', str_replace('"', '""', $fields)) . '"' . "\n";
    }

    /** @param array<int, array{sku: string, qty: string, parent_sku?: string}> $lines */
    public static function render(array $lines): string
    {
        $withParents = false;
        foreach ($lines as $line) {
            if (($line['parent_sku'] ?? '') !== '') {
                $withParents = true;
                break;
            }
        }

        $sheet = $withParents ? "sku,qty,parent_sku\n" : '';
        foreach ($lines as $line) {
            $sheet .= self::row($line['sku'], $line['qty'], $withParents ? ($line['parent_sku'] ?? '') : null);
        }
        return $sheet;
    }

    /**
     * @return array<int, array{sku: string, qty: string, line: int, parent_sku?: string}>
     * @throws LocalizedException
     */
    public function parse(string $text): array
    {
        if (strlen($text) > self::MAX_BYTES) {
            throw new LocalizedException(__('The order sheet must not exceed %1 bytes.', self::MAX_BYTES));
        }
        if (!mb_check_encoding($text, 'UTF-8')) {
            throw new LocalizedException(__('The order sheet must use valid UTF-8 encoding.'));
        }
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }

        $lines = preg_split('/\r\n|\n|\r/', $text);
        $items = [];
        $seen = [];
        $delimiter = null;
        $withParents = false;
        foreach ($lines as $index => $line) {
            $number = $index + 1;
            if (trim($line, " \t") === '') {
                continue;
            }
            $first = $delimiter === null;
            if ($first) {
                $delimiter = $this->delimiter($line);
            }
            $fields = $this->fields($line, $delimiter, $number);
            if ($first && $fields[0] === 'sku' && in_array($fields[1] ?? '', ['qty', 'quantity'], true)) {
                if (count($fields) === 2 || $fields === ['sku', $fields[1], 'parent_sku']) {
                    $withParents = count($fields) === 3;
                    continue;
                }
            }
            if ($withParents && count($fields) !== 3) {
                throw new LocalizedException(__('Line %1 must contain an SKU, a quantity and a parent SKU field.', $number));
            }
            if (!$withParents && count($fields) !== 2) {
                if (count($fields) === 3) {
                    throw new LocalizedException(__(
                        'Line %1 must contain exactly an SKU and a quantity unless the sheet starts with a sku,qty,parent_sku header.',
                        $number
                    ));
                }
                throw new LocalizedException(__('Line %1 must contain exactly an SKU and a quantity.', $number));
            }

            [$sku, $quantity] = $fields;
            if (!$this->validSku($sku)) {
                throw new LocalizedException(__('Line %1 must contain a nonblank SKU of at most 64 characters without control characters.', $number));
            }
            $parentSku = $fields[2] ?? '';
            if ($parentSku !== '' && !$this->validSku($parentSku)) {
                throw new LocalizedException(__(
                    'Line %1 must contain a nonblank parent SKU of at most 64 characters without control characters.',
                    $number
                ));
            }
            if ($parentSku === $sku) {
                throw new LocalizedException(__('Line %1 must use different SKUs for the variant and its parent.', $number));
            }
            if (!self::validQuantity($quantity)) {
                throw new LocalizedException(__('Line %1 must contain a positive quantity with up to 8 integer digits and 4 decimal places.', $number));
            }
            $key = 'sku:' . $sku;
            if (isset($seen[$key])) {
                throw new LocalizedException(__('Line %1 repeats the SKU from line %2.', $number, $seen[$key]));
            }
            if (count($items) >= self::MAX_LINES) {
                throw new LocalizedException(__('The order sheet must contain at most %1 products.', self::MAX_LINES));
            }
            $seen[$key] = $number;
            $item = ['sku' => $sku, 'qty' => Schedule::quantity($quantity), 'line' => $number];
            if ($parentSku !== '') {
                $item['parent_sku'] = $parentSku;
            }
            $items[] = $item;
        }
        if ($items === []) {
            throw new LocalizedException(__('Enter at least one SKU and quantity.'));
        }
        return $items;
    }

    public static function validQuantity(string $quantity): bool
    {
        return preg_match('/\A[0-9]{1,8}(?:\.[0-9]{1,4})?\z/', $quantity) === 1
            && str_replace(['0', '.'], '', $quantity) !== '';
    }

    private function validSku(string $sku): bool
    {
        return preg_match('/\p{Cc}/u', $sku) === 0
            && preg_match('/\A[\s\p{Z}]*\z/u', $sku) === 0
            && mb_strlen($sku, 'UTF-8') <= 64;
    }

    /** A tab outside quotes selects TSV. The first record fixes the delimiter. */
    private function delimiter(string $line): string
    {
        $quoted = false;
        $length = strlen($line);
        for ($i = 0; $i < $length; $i++) {
            if ($line[$i] === '"') {
                if ($quoted && $i + 1 < $length && $line[$i + 1] === '"') {
                    $i++;
                } else {
                    $quoted = !$quoted;
                }
            } elseif (!$quoted && $line[$i] === "\t") {
                return "\t";
            }
        }
        return ',';
    }

    /** Parse one physical line, rejecting malformed quoting and embedded newlines. */
    private function fields(string $line, string $delimiter, int $number): array
    {
        $fields = [];
        $length = strlen($line);
        $i = 0;
        while (true) {
            $field = '';
            if ($i < $length && $line[$i] === '"') {
                $i++;
                $closed = false;
                while ($i < $length) {
                    if ($line[$i] !== '"') {
                        $field .= $line[$i++];
                    } elseif ($i + 1 < $length && $line[$i + 1] === '"') {
                        $field .= '"';
                        $i += 2;
                    } else {
                        $i++;
                        $closed = true;
                        break;
                    }
                }
                if (!$closed || ($i < $length && $line[$i] !== $delimiter)) {
                    throw new LocalizedException(__('Line %1 contains invalid quoting.', $number));
                }
            } else {
                while ($i < $length && $line[$i] !== $delimiter) {
                    if ($line[$i] === '"') {
                        throw new LocalizedException(__('Line %1 contains invalid quoting.', $number));
                    }
                    $field .= $line[$i++];
                }
            }
            $fields[] = $field;
            if ($i >= $length) {
                break;
            }
            $i++;
        }
        return $fields;
    }
}
