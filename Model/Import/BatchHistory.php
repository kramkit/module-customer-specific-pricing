<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Import;

use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Exception\LocalizedException;

class BatchHistory
{
    public const PAGE_SIZE = 25;

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /** Return one summary per batch. The extra result indicates that another page exists. */
    public function search(mixed $websiteId, mixed $batchId, int $page): array
    {
        if ($websiteId !== '' && (!is_string($websiteId) || !preg_match('/\A[1-9][0-9]{0,4}\z/', $websiteId)
            || (int) $websiteId > 65535)
        ) {
            throw new LocalizedException(__('Select a valid website.'));
        }
        if ($batchId !== '' && (!is_string($batchId) || !preg_match('/\A[a-f0-9]{32}\z/', $batchId))) {
            throw new LocalizedException(__('Enter a batch ID containing exactly 32 lowercase hexadecimal characters.'));
        }

        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(AgreementManager::TABLE_NAME);
        $select = $connection->select()
            ->from(['agreement' => $table], [
                'batch_id',
                'created_at' => new Expression('MIN(agreement.created_at)'),
                'created_by' => new Expression('MIN(agreement.created_by)'),
                'member_count' => new Expression('COUNT(*)'),
                'metadata_count' => new Expression('COUNT(agreement.batch_size)'),
                'min_batch_size' => new Expression('MIN(agreement.batch_size)'),
                'max_batch_size' => new Expression('MAX(agreement.batch_size)'),
                'revoked_count' => new Expression('COUNT(agreement.revoked_at)'),
                'website_count' => new Expression('COUNT(DISTINCT agreement.website_id)'),
                'website_id' => new Expression('MIN(agreement.website_id)'),
                'latest_agreement_id' => new Expression('MAX(agreement.agreement_id)')
            ])
            ->where('agreement.batch_id IS NOT NULL')
            ->group('agreement.batch_id')
            ->order('latest_agreement_id DESC')
            ->limit(self::PAGE_SIZE + 1, ($page - 1) * self::PAGE_SIZE);
        if ($batchId !== '') {
            $select->where('agreement.batch_id = ?', $batchId);
        }
        if ($websiteId !== '') {
            // Match whole batches that have a row on this website so counts cover every member.
            $select->having('SUM(agreement.website_id = ?) > 0', (int) $websiteId);
        }
        return $connection->fetchAll($select);
    }
}
