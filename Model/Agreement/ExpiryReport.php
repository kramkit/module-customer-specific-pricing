<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Agreement;

use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;

class ExpiryReport
{
    public const PAGE_SIZE = 500;

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Stream currently effective agreements and active list rows in expiry order.
     * A nonrevoked successor that has not ended counts as renewed, including a scheduled successor.
     * The UTC window is fixed once for the entire report. End times are exclusive.
     */
    public function rows(mixed $website, mixed $days = 30, bool $includeRenewed = false): iterable
    {
        if ((!is_string($website) && !is_int($website))
            || !preg_match('/\A[1-9][0-9]{0,4}\z/', (string)$website) || (int)$website > 65535
        ) {
            throw new LocalizedException(__('Enter a valid positive website ID.'));
        }
        if (!in_array($days, [7, 30, 90, '7', '30', '90'], true)) {
            throw new LocalizedException(__('Choose an expiry window of 7, 30 or 90 days.'));
        }

        $timestamp = time();
        $now = gmdate('Y-m-d H:i:s', $timestamp);
        $cutoff = gmdate('Y-m-d H:i:s', $timestamp + (int)$days * 86400);
        $connection = $this->resource->getConnection();
        $lastEnd = null;
        $lastId = 0;
        do {
            $select = $this->query((int)$website, $now, $cutoff, $includeRenewed);
            if ($lastEnd !== null) {
                $select->where('(agreement.ends_at > ? OR (agreement.ends_at = ? AND agreement.agreement_id > '
                    . $lastId . '))', $lastEnd);
            }
            $select->order('agreement.ends_at ASC')->order('agreement.agreement_id ASC')->limit(self::PAGE_SIZE);
            $page = $connection->fetchAll($select);
            foreach ($page as $row) {
                $end = (string)$row['ends_at'];
                $id = (int)$row['agreement_id'];
                if ($id <= 0 || !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/', $end)
                    || ($lastEnd !== null && ($end < $lastEnd || ($end === $lastEnd && $id <= $lastId)))
                ) {
                    throw new LocalizedException(__('Expiry report pagination was inconsistent. Run the report again.'));
                }
                $lastEnd = $end;
                $lastId = $id;
                yield $this->project($row);
            }
        } while (count($page) === self::PAGE_SIZE);
    }

    /** Shared UTC eligibility query for the CLI, Admin queue and reminder totals. */
    public function query(int $website, string $now, string $cutoff, bool $includeRenewed = false): Select
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(AgreementManager::TABLE_NAME);
        $select = $connection->select()->from(
            ['agreement' => $table],
            ['agreement_id', 'customer_id', 'min_qty', 'ends_at', 'external_source', 'price_list_id', 'list_sku']
        )->joinInner(
            ['product' => $this->resource->getTableName('catalog_product_entity')],
            'product.entity_id = agreement.product_id',
            ['sku']
        )->joinLeft(
            ['price_list' => $this->resource->getTableName('kramkit_price_list')],
            'price_list.list_id = agreement.price_list_id AND price_list.website_id = agreement.website_id',
            ['list_code' => 'code', 'list_revision' => 'revision']
        )->joinLeft(
            ['successor' => $table],
            // Explicitly exclude the many unlinked rows so MySQL can estimate the renewal index range.
            'successor.renews_id = agreement.agreement_id AND successor.renews_id > 0'
            . ' AND successor.website_id = agreement.website_id AND successor.revoked_at IS NULL'
            . ' AND (successor.ends_at IS NULL OR successor.ends_at > ' . $connection->quote($now) . ')',
            ['current_successor_id' => 'agreement_id']
        )->where('agreement.website_id = ?', (int)$website)
            ->where('agreement.revoked_at IS NULL')
            ->where('agreement.starts_at IS NULL OR agreement.starts_at <= ?', $now)
            ->where('agreement.ends_at > ?', $now)
            ->where('agreement.ends_at <= ?', $cutoff)
            ->where("(agreement.price_list_id IS NULL AND agreement.customer_id IS NOT NULL)"
                . " OR (agreement.customer_id IS NULL AND price_list.status = 'active')");
        if (!$includeRenewed) {
            $select->where('successor.agreement_id IS NULL');
        }
        return $select;
    }

    public function project(array $row): array
    {
        // Explicit projection prevents contract values and references from entering the output.
        $item = [
            'customer_id' => isset($row['customer_id']) ? (int)$row['customer_id'] : null,
            'sku' => (string)($row['list_sku'] ?? $row['sku']),
            'agreement_id' => (int)$row['agreement_id'],
            'min_qty' => (string)$row['min_qty'],
            'ends_at' => (string)$row['ends_at'],
            'external_source' => $row['external_source'] ?? null,
            'price_list_id' => isset($row['price_list_id']) ? (int)$row['price_list_id'] : null,
            'list_code' => $row['list_code'] ?? null,
            'list_revision' => isset($row['list_revision']) ? (int)$row['list_revision'] : null
        ];
        if (isset($row['current_successor_id'])) {
            $item['current_successor_id'] = (int)$row['current_successor_id'];
        }
        return $item;
    }
}
