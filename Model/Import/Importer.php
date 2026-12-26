<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Import;

use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;

class Importer
{
    private ?string $batchId = null;

    public function __construct(
        private readonly CsvReader $reader,
        private readonly AgreementManager $agreements,
        private readonly ResourceConnection $resource
    ) {
    }

    /** Execute all validation and writes together. Validation mode rolls them all back. */
    public function import(
        string $path,
        bool $apply = false,
        int $actorId = 0,
        ?string $expectedDigest = null
    ): int {
        $this->batchId = null;
        $rows = $this->reader->read($path, $expectedDigest);
        return $this->importRows($rows, $apply, $actorId);
    }

    /** Validate every row and return a sample from the same input used for validation. */
    public function preview(string $path, int $actorId, string $digest): array
    {
        $this->batchId = null;
        $rows = $this->reader->read($path, $digest);
        return [
            'count' => $this->importRows($rows, false, $actorId),
            'sample' => array_slice($rows, 0, 5)
        ];
    }

    private function importRows(array $rows, bool $apply, int $actorId): int
    {
        $connection = $this->resource->getConnection();
        if ($connection->getTransactionLevel() !== 0) {
            throw new ImportException('Import requires a connection without an active transaction.');
        }
        $rowNumber = null;
        $owned = false;
        try {
            $batchId = $apply ? bin2hex(random_bytes(16)) : null;
            $connection->beginTransaction();
            $owned = true;
            foreach ($rows as $row) {
                $rowNumber = $row['row'];
                $agreementId = $this->agreements->create($row['input'], $actorId);
                if ($connection->getTransactionLevel() !== 1) {
                    throw new ImportException('The import transaction did not remain balanced.');
                }
                if ($batchId !== null && $connection->update(
                    $this->resource->getTableName(AgreementManager::TABLE_NAME),
                    ['batch_id' => $batchId, 'batch_size' => count($rows)],
                    ['agreement_id = ?' => $agreementId, 'batch_id IS NULL', 'revoked_at IS NULL']
                ) !== 1) {
                    throw new ImportException(sprintf('Row %d: import batch metadata could not be saved.', $rowNumber));
                }
            }
            $rowNumber = null;
            if ($apply) {
                $connection->commit();
            } else {
                $connection->rollBack();
            }
            $owned = false;
            $this->batchId = $batchId;
            return count($rows);
        } catch (\Throwable $error) {
            if ($owned) {
                try {
                    $this->rollback($connection);
                } catch (\Throwable) {
                    throw new ImportException('Import failed and rollback could not be confirmed. Check database health before retrying.');
                }
            }
            if ($error instanceof ImportException) {
                throw $error;
            }
            if ($error instanceof LocalizedException && $rowNumber !== null) {
                throw new ImportException(sprintf('Row %d: %s', $rowNumber, $error->getMessage()));
            }
            throw new ImportException($rowNumber === null
                ? 'Import failed because of an internal error. No changes were committed.'
                : sprintf('Row %d: the agreement could not be saved. No changes were committed.', $rowNumber));
        }
    }

    /** The successfully committed import batch, or null after validation or any failure. */
    public function getBatchId(): ?string
    {
        return $this->batchId;
    }

    private function rollback(AdapterInterface $connection): void
    {
        // Magento marks a nested rollback until the outermost level actually rolls back.
        while ($connection->getTransactionLevel() > 0) {
            $before = $connection->getTransactionLevel();
            $connection->rollBack();
            if ($connection->getTransactionLevel() >= $before) {
                throw new \RuntimeException('The transaction could not be rolled back.');
            }
        }
    }
}
