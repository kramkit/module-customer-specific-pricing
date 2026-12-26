<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Agreement;

use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

class BulkRenewal
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly InputValidator $validator,
        private readonly Renewal $renewal
    ) {
    }

    /** Load the selected predecessors together and calculate new terms without writing agreements. */
    public function preview(mixed $ids, mixed $endsAt, mixed $adjustment): array
    {
        $agreementIds = $this->parseAgreementIds($ids);
        if (!is_string($endsAt) || trim($endsAt) === '') {
            throw new LocalizedException(__('Enter a common renewal end date and time in UTC.'));
        }
        $endsAt = trim($endsAt);
        $adjustment = $this->parseAdjustment($adjustment);

        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(AgreementManager::TABLE_NAME);
        $select = $connection->select()->from(['agreement' => $table])
            ->joinInner(
                ['product' => $this->resource->getTableName('catalog_product_entity')],
                'product.entity_id = agreement.product_id',
                ['sku']
            )
            ->joinLeft(
                ['customer' => $this->resource->getTableName('customer_entity')],
                'customer.entity_id = agreement.customer_id',
                ['firstname', 'lastname']
            )
            ->joinLeft(
                ['successor' => $table],
                'successor.renews_id = agreement.agreement_id AND successor.renews_id > 0'
                . ' AND successor.revoked_at IS NULL',
                ['current_successor_id' => 'agreement_id']
            )
            ->where('agreement.agreement_id IN (?)', $agreementIds);
        $predecessors = array_column($connection->fetchAll($select), null, 'agreement_id');

        $rows = [];
        $reviews = [];
        $increases = 0;
        foreach ($agreementIds as $id) {
            $row = $predecessors[$id] ?? [];
            if (!$this->renewal->canSchedule($row, gmdate('Y-m-d H:i:s'))) {
                throw new LocalizedException(
                    __(
                        'Agreement #%1 is unavailable. Choose an unrevoked individual agreement with a future end, no current renewal and no external owner.',
                        $id
                    )
                );
            }

            try {
                $terms = $this->renewal->previewTerms($row, [
                    'price_type' => $row['price_type'],
                    'price_value' => $this->adjustPrice($row['price_type'], (string) $row['price_value'], $adjustment),
                    'ends_at' => $endsAt,
                    'reference' => $row['reference']
                ]);
            } catch (LocalizedException $exception) {
                throw new LocalizedException(
                    __('Agreement #%1 could not be renewed. %2', $id, $exception->getMessage()),
                    $exception
                );
            }

            $comparison = bccomp($terms['price_value'], (string) $row['price_value'], 4);
            if ($terms['price_type'] === 'percent') {
                $comparison = -$comparison;
            }
            $increases += (int) ($comparison > 0);
            $rows[] = [
                'agreement_id' => $id,
                'customer_name' => trim($row['firstname'] . ' ' . $row['lastname']),
                'old_price_value' => (string) $row['price_value'],
                'price_change' => $comparison,
                'terms' => $terms
            ];
            $reviews[$id] = [
                'changes' => array_intersect_key($terms, array_flip(['price_type', 'price_value', 'ends_at', 'reference'])),
                'snapshot' => $this->renewal->snapshot($row)
            ];
        }

        // The manager repeats the overlap check with locks included before each insert.
        $overlap = $connection->fetchOne(
            $connection->select()->from(['predecessor' => $table], ['agreement_id'])
                ->joinInner(
                    ['conflict' => $table],
                    'conflict.website_id = predecessor.website_id'
                    . ' AND conflict.customer_id = predecessor.customer_id'
                    . ' AND conflict.product_id = predecessor.product_id'
                    . ' AND conflict.min_qty = predecessor.min_qty',
                    []
                )
                ->where('predecessor.agreement_id IN (?)', $agreementIds)
                ->where('conflict.revoked_at IS NULL')
                ->where('conflict.ends_at IS NULL OR conflict.ends_at > predecessor.ends_at')
                ->where('conflict.starts_at IS NULL OR conflict.starts_at < ?', $endsAt)
                ->order('predecessor.agreement_id ASC')
                ->limit(1)
        );
        if ($overlap !== false) {
            throw new LocalizedException(
                __('The proposed renewal for agreement #%1 overlaps an agreement at the same minimum quantity.', $overlap)
            );
        }

        return [
            'rows' => $rows,
            'reviews' => $reviews,
            'increases' => $increases,
            'ends_at' => $endsAt,
            'adjustment' => $adjustment
        ];
    }

    /** Validate the IDs posted by the individual agreement selection form. */
    public function validateAgreementIds(mixed $values): array
    {
        if (!is_array($values) || !array_is_list($values) || !$values || count($values) > Renewal::MAX_AGREEMENTS) {
            throw new LocalizedException(__('Enter between 1 and %1 distinct agreement IDs.', Renewal::MAX_AGREEMENTS));
        }

        $ids = [];
        foreach ($values as $value) {
            $id = $this->validator->validateId($value, 'agreement_id');
            if (isset($ids[$id])) {
                throw new LocalizedException(__('Enter agreement #%1 only once.', $id));
            }
            $ids[$id] = $id;
        }
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    private function parseAgreementIds(mixed $input): array
    {
        $values = is_string($input) && strlen($input) <= 4096
            ? preg_split('/[\s,]+/', $input, -1, PREG_SPLIT_NO_EMPTY)
            : [];
        return $this->validateAgreementIds($values);
    }

    private function parseAdjustment(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (!is_string($value)) {
            throw new LocalizedException(__('Enter a signed price adjustment percentage with up to four decimal places.'));
        }
        $value = trim($value);
        if ($value !== '' && !preg_match('/\A[+-]?[0-9]{1,8}(?:\.[0-9]{1,4})?\z/', $value)) {
            throw new LocalizedException(__('Enter a signed price adjustment percentage with up to four decimal places.'));
        }
        return $value;
    }

    private function adjustPrice(string $type, string $value, string $adjustment): string
    {
        if ($adjustment === '' || bccomp($adjustment, '0', 4) === 0) {
            return $value;
        }
        $factor = bcadd('1', bcdiv($adjustment, '100', 6), 6);
        $adjusted = $type === 'percent'
            ? bcsub('100', bcmul(bcsub('100', $value, 4), $factor, 10), 10)
            : bcmul($value, $factor, 10);

        if (bccomp($adjusted, '0', 10) <= 0) {
            throw new LocalizedException(__('The price adjustment must leave a positive price or percentage discount.'));
        }
        // Both types store positive terms to four decimal places.
        return bcadd($adjusted, '0.00005', 4);
    }
}
