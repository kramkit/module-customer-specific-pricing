<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Import;

use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

class BatchUndo
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /** Preview is read-only. Applying revokes the complete unchanged batch atomically. */
    public function undo(string $batchId, bool $apply = false, int $actorId = 0): int
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/', $batchId)) {
            throw new ImportException('Enter a batch ID containing exactly 32 lowercase hexadecimal characters.');
        }
        $connection = $this->resource->getConnection();
        if ($apply && $connection->getTransactionLevel() !== 0) {
            throw new ImportException('Undo requires a connection without an active transaction.');
        }
        $owned = false;
        try {
            if ($apply) {
                $connection->beginTransaction();
                $owned = true;
            }
            $table = $this->resource->getTableName(AgreementManager::TABLE_NAME);
            $select = $connection->select()->from($table, ['agreement_id', 'batch_size', 'revoked_at'])
                ->where('batch_id = ?', $batchId)->order('agreement_id ASC')->limit(CsvReader::MAX_ROWS + 1);
            if ($apply) {
                $select->forUpdate();
            }
            $rows = $connection->fetchAll($select);
            $count = $this->validateMembers($rows);
            if ($apply) {
                $updated = $connection->update(
                    $table,
                    ['revoked_at' => gmdate('Y-m-d H:i:s'), 'revoked_by' => $actorId],
                    ['batch_id = ?' => $batchId, 'revoked_at IS NULL']
                );
                if ($updated !== $count || $connection->getTransactionLevel() !== 1) {
                    throw new ImportException('The batch changed during undo. No changes were committed.');
                }
                $connection->commit();
                $owned = false;
            }
            return $count;
        } catch (\Throwable $error) {
            if ($owned) {
                try {
                    $this->rollback($connection);
                } catch (\Throwable) {
                    throw new ImportException('Undo failed and rollback could not be confirmed. Check database health before retrying.');
                }
            }
            if ($error instanceof ImportException) {
                throw $error;
            }
            throw new ImportException('Undo failed because of an internal error.');
        }
    }

    private function validateMembers(array $rows): int
    {
        if (!$rows) {
            throw new ImportException('The batch does not exist.');
        }
        $count = count($rows);
        foreach ($rows as $row) {
            $size = $row['batch_size'] ?? null;
            if ((!is_int($size) && !is_string($size)) || !preg_match('/\A[1-9][0-9]{0,4}\z/', (string)$size)
                || (int)$size > CsvReader::MAX_ROWS || (int)$size !== $count
            ) {
                throw new ImportException('The batch is incomplete or its audit metadata is inconsistent. Undo is not allowed.');
            }
            if (!array_key_exists('revoked_at', $row) || $row['revoked_at'] !== null) {
                throw new ImportException('A batch agreement has already been revoked or replaced. Undo is not allowed.');
            }
        }
        return $count;
    }

    private function rollback(AdapterInterface $connection): void
    {
        while ($connection->getTransactionLevel() > 0) {
            $before = $connection->getTransactionLevel();
            $connection->rollBack();
            if ($connection->getTransactionLevel() >= $before) {
                throw new \RuntimeException('The transaction could not be rolled back.');
            }
        }
    }
}
