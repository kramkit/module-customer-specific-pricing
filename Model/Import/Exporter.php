<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Import;

use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use Magento\Framework\App\ResourceConnection;

class Exporter
{
    public const PAGE_SIZE = 500;

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /** Export nonrevoked agreements using live product SKUs and the reusable import columns. */
    public function export(string $path, string $websiteId, ?string $customerId = null, ?string $batchId = null): int
    {
        $website = $this->id($websiteId, 65535, 'website');
        $customer = $customerId === null ? null : $this->id($customerId, 4294967295, 'customer');
        if ($batchId !== null && !preg_match('/\A[a-f0-9]{32}\z/', $batchId)) {
            throw new ImportException('Enter a batch ID containing exactly 32 lowercase hexadecimal characters.');
        }
        $handle = $this->open($path);
        $complete = false;
        try {
            $this->write($handle, CsvReader::HEADERS);
            $connection = $this->resource->getConnection();
            $lastId = 0;
            $count = 0;
            do {
                $select = $connection->select()->from(
                    ['agreement' => $this->resource->getTableName(AgreementManager::TABLE_NAME)],
                    ['agreement_id', 'website_id', 'customer_id', 'currency_code', 'min_qty',
                        'price_type', 'price_value', 'starts_at', 'ends_at', 'reference']
                )->joinInner(
                    ['product' => $this->resource->getTableName('catalog_product_entity')],
                    'product.entity_id = agreement.product_id',
                    ['sku']
                )->where('agreement.website_id = ?', $website)
                    ->where('agreement.price_list_id IS NULL')
                    ->where('agreement.revoked_at IS NULL')->where('agreement.agreement_id > ?', $lastId)
                    ->order('agreement.agreement_id ASC')->limit(self::PAGE_SIZE);
                if ($customer !== null) {
                    $select->where('agreement.customer_id = ?', $customer);
                }
                if ($batchId !== null) {
                    $select->where('agreement.batch_id = ?', $batchId);
                }
                $rows = $connection->fetchAll($select);
                foreach ($rows as $row) {
                    $id = $this->id((string)($row['agreement_id'] ?? ''), 4294967295, 'agreement');
                    if ($id <= $lastId) {
                        throw new ImportException('Export stopped because agreement pagination was inconsistent.');
                    }
                    $cells = [];
                    foreach (CsvReader::HEADERS as $field) {
                        if (!array_key_exists($field, $row) || (!is_string($row[$field]) && !is_int($row[$field])
                            && !($row[$field] === null && in_array($field, ['starts_at', 'ends_at', 'reference'], true)))
                        ) {
                            throw new ImportException('Export stopped because an agreement contained invalid CSV data.');
                        }
                        $cell = (string)$row[$field];
                        if (preg_match('//u', $cell) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $cell)
                            || preg_match('/\A[\p{Z}\p{C}]*[=+\-@]/u', $cell)
                        ) {
                            throw new ImportException(sprintf('Export row %d: unsafe spreadsheet formula prefix or unsupported text.', $count + 2));
                        }
                        $cells[] = $cell;
                    }
                    $this->write($handle, $cells);
                    $lastId = $id;
                    ++$count;
                }
            } while (count($rows) === self::PAGE_SIZE);
            if (!@fflush($handle)) {
                throw new ImportException('The export file could not be written completely.');
            }
            $closed = @fclose($handle);
            $handle = null;
            if (!$closed) {
                throw new ImportException('The export file could not be closed safely.');
            }
            $complete = true;
            return $count;
        } catch (\Throwable $error) {
            if ($error instanceof ImportException) {
                throw $error;
            }
            throw new ImportException('Export failed because of an internal error.');
        } finally {
            if (is_resource($handle)) {
                @fclose($handle);
            }
            if (!$complete && !@unlink($path)) {
                throw new ImportException('Export failed and the incomplete private file could not be removed. Remove it before retrying.');
            }
        }
    }

    private function open(string $path)
    {
        if ($path === '' || str_contains($path, "\0") || preg_match('/\A[A-Za-z][A-Za-z0-9+.-]*:/', $path)
            || !stream_is_local($path)
        ) {
            throw new ImportException('Use a new local file path. URLs and stream wrappers are not allowed.');
        }
        $mask = umask(0077);
        try {
            $handle = @fopen($path, 'x+b');
        } finally {
            umask($mask);
        }
        if ($handle === false) {
            throw new ImportException('The export destination must be a new writable local file. Existing files are never overwritten.');
        }
        if (!@chmod($path, 0600)) {
            @fclose($handle);
            if (!@unlink($path)) {
                throw new ImportException('The export file could not be secured or removed. Remove it before retrying.');
            }
            throw new ImportException('The export file could not be secured.');
        }
        return $handle;
    }

    private function id(string $value, int $maximum, string $field): int
    {
        if (!preg_match('/\A[1-9][0-9]{0,9}\z/', $value) || (int)$value > $maximum) {
            throw new ImportException(sprintf('Enter a valid positive %s ID.', $field));
        }
        return (int)$value;
    }

    /** @param resource $handle */
    private function write($handle, array $cells): void
    {
        if (@fputcsv($handle, $cells, ',', '"', '', "\n") === false) {
            throw new ImportException('The export file could not be written completely.');
        }
    }
}
