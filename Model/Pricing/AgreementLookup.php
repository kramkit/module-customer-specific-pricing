<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Pricing;

use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use KramKit\CustomerSpecificPricing\Model\PriceList\Manager;
use Magento\Customer\Model\Config\Share;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\Store;

/** One current, website-bound read per batch. Never cache across buyers or collections. */
class AgreementLookup
{
    public function __construct(
        private readonly ResourceConnection $resources,
        private readonly Share $sharing
    ) {
    }

    /**
     * Leave the quantity unbounded for price books, next-break suggestions and explanations.
     *
     * @return array<int, list<array<string, mixed>>> Active breaks grouped by product ID.
     */
    public function active(
        Store $store,
        int $customerId,
        array $productIds,
        ?int $at = null,
        ?float $maxQty = null
    ): array {
        $websiteId = (int)$store->getWebsiteId();
        if ($customerId <= 0 || $websiteId <= 0 || !$productIds) {
            return [];
        }
        $db = $this->resources->getConnection();
        [$direct, $shared] = $this->sources($store, $customerId, $at);
        $ids = array_unique(array_map('intval', $productIds));
        $direct->where('a.product_id IN (?)', $ids);
        $shared->where('a.product_id IN (?)', $ids);
        if ($maxQty !== null && is_finite($maxQty) && $maxQty < 100000000) {
            // Match Calculator's four-place threshold comparison, including fractional line quantities.
            $limit = number_format($maxQty, 4, '.', '');
            $direct->where('a.min_qty <= CAST(? AS DECIMAL(13,4))', $limit);
            $shared->where('a.min_qty <= CAST(? AS DECIMAL(13,4))', $limit);
        }
        // A top-level UNION ALL can stream both indexed branches without a global temporary table.
        $query = $db->select()->union([$direct, $shared], Select::SQL_UNION_ALL);
        $result = [];
        foreach ($db->fetchAll($query) as $row) {
            $result[(int)$row['product_id']][] = $row;
        }
        // Only competing breaks for the same product need deterministic precedence.
        foreach ($result as $id => $rows) {
            if (count($rows) > 1) {
                usort($result[$id], static fn (array $a, array $b): int =>
                    ($b['min_qty'] <=> $a['min_qty'])
                    ?: ($a['shared_source'] <=> $b['shared_source'])
                    ?: ($a['agreement_id'] <=> $b['agreement_id'])
                );
            }
        }
        return $result;
    }

    /** Check current coverage without loading or sorting the agreement payload. */
    public function hasActive(Store $store, int $customerId, array $productIds, ?int $at = null): bool
    {
        if ($customerId <= 0 || (int)$store->getWebsiteId() <= 0 || !$productIds) {
            return false;
        }
        $db = $this->resources->getConnection();
        $ids = array_unique(array_map('intval', $productIds));
        $branches = [];
        foreach ($this->sources($store, $customerId, $at) as $source) {
            $source->reset(Select::COLUMNS)->columns(['present' => new Expression('1')])
                ->where('a.product_id IN (?)', $ids)->limit(1);
            $branches[] = $db->select()->from(['candidate' => $source], ['present']);
        }
        $query = $db->select()->union($branches, Select::SQL_UNION_ALL)->limit(1);
        return (bool)$db->fetchOne($query);
    }

    /** Candidate IDs only. Catalog access, saleability and actual savings must still be checked. */
    public function productIds(
        Store $store,
        int $customerId,
        int $after,
        int $limit,
        Select $catalog
    ): array {
        if ($customerId < 1 || (int)$store->getWebsiteId() < 1 || $after < 0 || $limit < 1 || $limit > 50) {
            return [];
        }
        $db = $this->resources->getConnection();
        $branches = [];
        foreach ($this->sources($store, $customerId) as $source) {
            $source->reset(Select::COLUMNS)->columns(['product_id'], 'a')->distinct()
                ->where('a.product_id > ?', $after)->order('a.product_id ASC')->limit($limit);
            $source->joinInner(['catalog' => $catalog], 'catalog.entity_id = a.product_id', []);
            // Limit each branch before the merge, including when one buyer owns many lists.
            $branches[] = $db->select()->from(['slice' => $source], ['product_id']);
        }
        $query = $db->select()->from(['matches' => $db->select()->union($branches)], ['product_id'])
            ->order('product_id ASC')->limit($limit);
        return array_map('intval', $db->fetchCol($query));
    }

    /** @return array{Select, Select} */
    private function sources(Store $store, int $customerId, ?int $at = null): array
    {
        $websiteId = (int)$store->getWebsiteId();
        $db = $this->resources->getConnection();
        $now = gmdate('Y-m-d H:i:s', $at);
        $base = $db->select()->from(
            ['a' => $this->resources->getTableName(AgreementManager::TABLE_NAME)],
            ['agreement_id', 'product_id', 'min_qty', 'price_type', 'price_value', 'price_list_id', 'ends_at']
        )->joinInner(
            ['link' => $this->resources->getTableName('catalog_product_website')],
            'link.product_id = a.product_id AND link.website_id = a.website_id',
            []
        )->where('a.website_id = ?', $websiteId)
            ->where('a.currency_code = ?', $store->getBaseCurrencyCode())
            ->where('a.revoked_at IS NULL')
            ->where('a.starts_at IS NULL OR a.starts_at <= ?', $now)
            ->where('a.ends_at IS NULL OR a.ends_at > ?', $now);
        if (!$this->sharing->isGlobalScope()) {
            $base->joinInner(
                ['buyer' => $this->resources->getTableName('customer_entity')],
                'buyer.website_id = a.website_id',
                []
            )->where('buyer.entity_id = ?', $customerId);
        }

        // Each branch uses its own customer index. Resolve both sources in one consistent read.
        $direct = (clone $base)->where('a.customer_id = ?', $customerId)->where('a.price_list_id IS NULL')
            ->columns(['shared_source' => new Expression('0')]);
        $shared = (clone $base)->where('a.customer_id IS NULL')
            ->joinInner(
                ['membership' => $this->resources->getTableName(Manager::MEMBER)],
                'membership.list_id = a.price_list_id',
                []
            )->where('membership.customer_id = ?', $customerId)
            ->joinInner(
                ['header' => $this->resources->getTableName(Manager::HEADER)],
                'header.list_id = a.price_list_id AND header.website_id = a.website_id'
                . ' AND header.currency_code = a.currency_code',
                []
            )->where('header.status = ?', 'active')
            ->joinInner(
                ['entity' => $this->resources->getTableName('catalog_product_entity')],
                'entity.entity_id = a.product_id AND CAST(entity.sku AS BINARY) = CAST(a.list_sku AS BINARY)',
                []
            )->columns(['shared_source' => new Expression('1')]);
        return [$direct, $shared];
    }
}
