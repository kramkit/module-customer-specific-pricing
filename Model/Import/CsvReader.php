<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Import;

class CsvReader
{
    public const MAX_BYTES = 5242880;
    public const MAX_ROWS = 10000;
    public const HEADERS = [
        'website_id', 'customer_id', 'sku', 'currency_code', 'min_qty', 'price_type',
        'price_value', 'starts_at', 'ends_at', 'reference'
    ];

    /** @return list<array{row: int, input: array<string, string|null>}> */
    public function read(string $path, ?string $expectedDigest = null): array
    {
        if ($path === '' || str_contains($path, '://') || str_contains($path, "\0")
            || !stream_is_local($path) || !is_file($path) || !is_readable($path)
        ) {
            throw new ImportException('Use a readable local regular CSV file. URLs and stream wrappers are not allowed.');
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new ImportException('The CSV file could not be opened.');
        }
        try {
            $stat = fstat($handle);
            if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
                throw new ImportException('Use a local regular CSV file.');
            }
            if ($stat['size'] > self::MAX_BYTES) {
                throw new ImportException('The CSV file exceeds the 5 MiB limit.');
            }
            $contents = stream_get_contents($handle, self::MAX_BYTES + 1);
            if ($contents === false) {
                throw new ImportException('The CSV file could not be read.');
            }
        } finally {
            fclose($handle);
        }
        if (strlen($contents) > self::MAX_BYTES) {
            throw new ImportException('The CSV file exceeds the 5 MiB limit.');
        }
        if ($expectedDigest !== null && !hash_equals($expectedDigest, hash('sha256', $contents))) {
            throw new ImportException('The CSV file differs from the reviewed upload. Preview the intended file again.');
        }
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }
        $lines = preg_split('/\r\n|\n|\r/', $contents, self::MAX_ROWS + 3);
        if (end($lines) === '') {
            array_pop($lines);
        }
        if (!$lines || $this->parseLine($lines[0], 1) !== self::HEADERS) {
            throw new ImportException('Row 1: use the exact documented CSV headers in the documented order.');
        }
        $count = count($lines) - 1;
        if ($count < 1 || $count > self::MAX_ROWS) {
            throw new ImportException('The CSV file must contain between 1 and 10000 data rows.');
        }
        $result = [];
        foreach (array_slice($lines, 1) as $index => $line) {
            $row = $index + 2;
            $cells = $this->parseLine($line, $row);
            if (count($cells) !== count(self::HEADERS)) {
                throw new ImportException(sprintf('Row %d: the number of fields must match the header.', $row));
            }
            $input = array_combine(self::HEADERS, $cells);
            foreach ($input as $field => $value) {
                if ($field !== 'sku') {
                    $input[$field] = trim($value);
                }
            }
            $input['min_qty'] = $input['min_qty'] === '' ? '1' : $input['min_qty'];
            foreach (['starts_at', 'ends_at', 'reference'] as $field) {
                $input[$field] = $input[$field] === '' ? null : $input[$field];
            }
            $result[] = ['row' => $row, 'input' => $input];
        }
        return $result;
    }

    /** @return list<string> */
    private function parseLine(string $line, int $row): array
    {
        if (preg_match('//u', $line) !== 1) {
            throw new ImportException(sprintf('Row %d: use valid UTF-8.', $row));
        }
        if ($line === '' || preg_match('/[\x00-\x1F\x7F]/', $line)
            || preg_match('/\A(?:[^",]*|"(?:[^"]|"")*")(?:,(?:[^",]*|"(?:[^"]|"")*"))*\z/D', $line) !== 1
        ) {
            throw new ImportException(sprintf('Row %d: malformed CSV or unsupported control characters.', $row));
        }
        return str_getcsv($line, ',', '"', '');
    }
}
