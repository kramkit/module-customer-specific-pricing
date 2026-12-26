<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\PriceList;

use Magento\Framework\Exception\LocalizedException;

final class CsvLine
{
    public static function parse(string $line, int $number): array
    {
        if (preg_match('//u', $line) !== 1) {
            throw new LocalizedException(__('Row %1: use valid UTF-8.', $number));
        }
        if ($line === '' || preg_match('/\p{Cc}/u', $line)
            || preg_match('/\A(?:[^",]*|"(?:[^"]|"")*")(?:,(?:[^",]*|"(?:[^"]|"")*"))*\z/D', $line) !== 1
        ) {
            throw new LocalizedException(__('Row %1: malformed CSV or unsupported control characters.', $number));
        }
        return str_getcsv($line, ',', '"', '');
    }
}
