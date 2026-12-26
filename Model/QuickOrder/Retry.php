<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\QuickOrder;

use Magento\Customer\Model\Session;
use Magento\Framework\Exception\LocalizedException;

/** Carries the requested quantities back to My Prices after a failed confirmation. */
class Retry
{
    private const KEY = 'kramkit_quick_order_retry';
    private const LIFETIME = 900;

    public function __construct(
        private readonly Session $session,
        private readonly Sheet $sheet
    ) {
    }

    public function remember(int $customerId, int $storeId, array $lines): void
    {
        if ($customerId < 1 || $storeId < 1 || $this->editableSheet($lines) === '') {
            return;
        }

        $this->session->setData(self::KEY, [
            'buyer' => $customerId,
            'store' => $storeId,
            'expires' => time() + self::LIFETIME,
            'lines' => array_map(static fn (array $line): array => [
                'line' => $line['line'],
                'sku' => $line['sku'],
                'qty' => $line['qty'],
            ] + array_intersect_key($line, ['parent_sku' => true]), $lines),
        ]);
    }

    public function clear(): void
    {
        $this->session->unsetData(self::KEY);
    }

    public function take(int $customerId, int $storeId): string
    {
        $draft = $this->session->getData(self::KEY);
        if (!is_array($draft)) {
            return '';
        }
        if (!is_int($draft['expires'] ?? null) || $draft['expires'] <= time()) {
            $this->clear();
            return '';
        }
        if ($customerId < 1 || $storeId < 1 || ($draft['buyer'] ?? null) !== $customerId
            || ($draft['store'] ?? null) !== $storeId
        ) {
            return '';
        }

        $this->clear();
        return is_array($draft['lines'] ?? null) ? $this->editableSheet($draft['lines']) : '';
    }

    private function editableSheet(array $lines): string
    {
        if (!array_is_list($lines) || $lines === [] || count($lines) > Sheet::MAX_LINES) {
            return '';
        }

        $bytes = 0;
        foreach ($lines as $line) {
            if (!is_array($line) || !is_int($line['line'] ?? null) || $line['line'] < 1
                || !is_string($line['sku'] ?? null) || !is_string($line['qty'] ?? null)
                || (array_key_exists('parent_sku', $line) && !is_string($line['parent_sku']))
            ) {
                return '';
            }
            $bytes += strlen($line['sku']) + strlen($line['qty']) + strlen($line['parent_sku'] ?? '');
            if ($bytes > Sheet::MAX_BYTES) {
                return '';
            }
        }

        $csv = Sheet::render($lines);
        try {
            if (count($this->sheet->parse($csv)) !== count($lines)) {
                return '';
            }
        } catch (LocalizedException) {
            return '';
        }
        return $csv;
    }
}
