<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Agreement;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Exception\LocalizedException;

class ExpirationQueue
{
    private const PAGE_SIZE = 25;
    private const TYPES = [
        'manual' => 'agreement.price_list_id IS NULL AND agreement.external_source IS NULL',
        'external' => 'agreement.price_list_id IS NULL AND agreement.external_source IS NOT NULL',
        'shared' => 'agreement.price_list_id IS NOT NULL',
    ];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ExpiryReport $report
    ) {
    }

    public function page(int $websiteId, int $days, string $type, int $page, bool $includeShared): array
    {
        if ($page < 1 || ($type !== 'all' && !isset(self::TYPES[$type])) || (!$includeShared && $type === 'shared')) {
            throw new LocalizedException(__('Select a valid expiration filter and page.'));
        }
        $summary = $this->summary($websiteId, $days, $includeShared);
        $pages = max(1, (int)ceil($summary['counts'][$type === 'all' ? 'total' : $type] / self::PAGE_SIZE));
        $page = min($pages, $page);
        $query = $this->report->query($websiteId, $summary['as_of'], $summary['cutoff']);
        if (!$includeShared) {
            $query->where('agreement.price_list_id IS NULL');
        }
        if ($type !== 'all') {
            $query->where(self::TYPES[$type]);
        }
        $query->order('agreement.ends_at ASC')->order('agreement.agreement_id ASC')->limitPage($page, self::PAGE_SIZE);
        $rows = array_map([$this->report, 'project'], $this->resource->getConnection()->fetchAll($query));
        return $summary + ['rows' => $rows, 'page' => $page, 'pages' => $pages];
    }

    /** Count contracts in SQL. No customer, SKU or pricing fields are returned to the reminder job. */
    public function summary(int $websiteId, int $days, bool $includeShared = true, ?int $at = null): array
    {
        if ($websiteId < 1 || $websiteId > 65535 || !in_array($days, [7, 30, 90], true)) {
            throw new LocalizedException(__('Choose a website and a window of 7, 30 or 90 days.'));
        }
        $at ??= time();
        $now = gmdate('Y-m-d H:i:s', $at);
        $cutoff = gmdate('Y-m-d H:i:s', $at + $days * 86400);
        $query = $this->report->query($websiteId, $now, $cutoff)->reset(Select::COLUMNS);
        if (!$includeShared) {
            $query->where('agreement.price_list_id IS NULL');
        }
        $columns = ['earliest' => new Expression('MIN(agreement.ends_at)')];
        foreach (self::TYPES as $type => $condition) {
            $columns[$type] = new Expression('SUM(CASE WHEN ' . $condition . ' THEN 1 ELSE 0 END)');
        }
        $row = $this->resource->getConnection()->fetchRow($query->columns($columns));
        $counts = [
            'manual' => (int)$row['manual'],
            'external' => (int)$row['external'],
            'shared' => $includeShared ? (int)$row['shared'] : 0,
        ];
        $counts['total'] = array_sum($counts);
        return ['counts' => $counts, 'as_of' => $now, 'cutoff' => $cutoff, 'earliest' => $row['earliest']];
    }
}
