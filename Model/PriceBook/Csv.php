<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\PriceBook;

class Csv
{
    public function render(array $page): string
    {
        $stream = fopen('php://memory', 'w+');
        if ($stream === false) {
            throw new \RuntimeException('Unable to create the price download.');
        }
        try {
            $this->write($stream, ['sku', 'name', 'kind', 'quantity', 'unit_price', 'currency', 'includes_tax', 'ends_at']);
            foreach ($page['items'] as $item) {
                $this->write($stream, [
                    $item['sku'], $item['name'], 'current', $item['quantity'],
                    $this->amount($item['unit_price']), $page['currency'], $page['includes_tax'] ? '1' : '0',
                    $item['ends_at'] ?? '',
                ]);
                foreach ($item['breaks'] as $break) {
                    $this->write($stream, [
                        $item['sku'], $item['name'], 'tier', $break['quantity'],
                        $this->amount($break['unit_price']), $page['currency'], $page['includes_tax'] ? '1' : '0', '',
                    ]);
                }
            }
            rewind($stream);
            $contents = stream_get_contents($stream);
            if ($contents === false) {
                throw new \RuntimeException('Unable to create the price download.');
            }
            return $contents;
        } finally {
            fclose($stream);
        }
    }

    private function amount(?float $amount): string
    {
        return $amount === null ? '' : number_format($amount, 4, '.', '');
    }

    private function write($stream, array $fields): void
    {
        $fields = array_map(static function (string $value): string {
            // Spreadsheet applications may ignore leading Unicode whitespace before a formula.
            return preg_match('/\A[\s\p{Z}\p{C}]*[=+\-@]/u', $value) === 1
                || preg_match('/\A[\t\r\n]/', $value) === 1 ? "'" . $value : $value;
        }, $fields);
        if (fputcsv($stream, $fields, ',', '"', '', "\r\n") === false) {
            throw new \RuntimeException('Unable to create the price download.');
        }
    }
}
