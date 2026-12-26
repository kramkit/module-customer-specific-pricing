<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Agreement;

use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;

class Renewal
{
    public const MAX_AGREEMENTS = 100;
    private const SCOPE_FIELDS = ['website_id', 'customer_id', 'sku', 'currency_code', 'min_qty'];
    private const TERM_FIELDS = ['price_type', 'price_value', 'ends_at', 'reference'];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly AgreementManager $manager,
        private readonly InputValidator $validator
    ) {
    }

    public function canSchedule(array $row, string $now): bool
    {
        return !empty($row['customer_id'])
            && !isset($row['price_list_id'])
            && !isset($row['revoked_at'])
            && !isset($row['external_source'])
            && !isset($row['current_successor_id'])
            && isset($row['ends_at'])
            && $row['ends_at'] > $now;
    }

    public function snapshot(array $row): string
    {
        $fields = array_merge(
            self::SCOPE_FIELDS,
            self::TERM_FIELDS,
            ['agreement_id', 'product_id', 'price_list_id', 'starts_at', 'revoked_at', 'external_source', 'renews_id']
        );
        $reviewed = [];
        foreach ($fields as $field) {
            $reviewed[$field] = isset($row[$field]) ? (string) $row[$field] : null;
        }
        return hash('sha256', json_encode($reviewed, JSON_THROW_ON_ERROR));
    }

    /** Return normalized successor terms for Admin review. */
    public function preview(int $agreementId, array $changes, string $expectedSnapshot): array
    {
        $this->validator->validateId($agreementId, 'agreement_id');
        $row = $this->manager->search(['agreement_id' => $agreementId], 1)[0] ?? [];
        $this->assertReviewable($row, $expectedSnapshot);
        return $this->successor($row, $changes);
    }

    /** Normalize successor terms from the row already loaded by a bulk preview. */
    public function previewTerms(array $row, array $changes): array
    {
        if (!$this->canSchedule($row, gmdate('Y-m-d H:i:s'))) {
            throw new LocalizedException(__('This agreement is unavailable for renewal. Review the agreement again.'));
        }
        return $this->successor($row, $changes);
    }

    /** Create and link a successor when the reviewed predecessor still has a future end. */
    public function schedule(int $agreementId, array $changes, int $actorId, string $expectedSnapshot): int
    {
        return $this->scheduleMany([
            $agreementId => ['changes' => $changes, 'snapshot' => $expectedSnapshot]
        ], $actorId)[$agreementId];
    }

    /**
     * @param array<int, array{changes: array, snapshot: string}> $reviews
     * @return array<int, int> Predecessor IDs mapped to successor IDs
     */
    public function scheduleMany(array $reviews, int $actorId): array
    {
        if (!$reviews || count($reviews) > self::MAX_AGREEMENTS) {
            throw new LocalizedException(__('Choose between 1 and %1 agreements to renew.', self::MAX_AGREEMENTS));
        }
        foreach (array_keys($reviews) as $agreementId) {
            $this->validator->validateId($agreementId, 'agreement_id');
        }
        $this->validator->validateActor($actorId);
        if ($actorId <= 0) {
            throw new LocalizedException(__('Sign in to the Admin again before scheduling a renewal.'));
        }
        ksort($reviews, SORT_NUMERIC);

        $connection = $this->resource->getConnection();
        if ($connection->getTransactionLevel() !== 0) {
            throw new LocalizedException(__('A renewal must run in its own transaction. Try again.'));
        }
        $table = $this->resource->getTableName(AgreementManager::TABLE_NAME);
        $connection->beginTransaction();
        try {
            $agreements = $this->lockPredecessors($connection, $table, array_keys($reviews));
            $inputs = [];
            foreach ($agreements as $agreementId => $row) {
                $review = $reviews[$agreementId];
                try {
                    $this->assertReviewable($row, $review['snapshot']);
                    $currentSuccessor = $connection->fetchOne(
                        $connection->select()->from($table, ['agreement_id'])->where('renews_id = ?', $agreementId)
                            ->where('revoked_at IS NULL')->limit(1)->forUpdate()
                    );
                    if ($currentSuccessor !== false) {
                        throw new LocalizedException(__('A renewal is already scheduled for this agreement.'));
                    }
                    $inputs[$agreementId] = $this->successor($row, $review['changes']);
                } catch (LocalizedException $exception) {
                    throw $this->identifyAgreement($agreementId, $exception);
                }
            }

            $successors = [];
            foreach ($inputs as $agreementId => $input) {
                try {
                    $newId = $this->manager->create($input, $actorId);
                    $this->linkSuccessor($connection, $table, $agreements[$agreementId], $input, $newId);
                    $successors[$agreementId] = $newId;
                } catch (LocalizedException $exception) {
                    throw $this->identifyAgreement($agreementId, $exception);
                }
            }
            $now = gmdate('Y-m-d H:i:s');
            foreach ($inputs as $agreementId => $input) {
                if ($input['starts_at'] <= $now) {
                    throw new LocalizedException(
                        __('Agreement #%1 expired while scheduling. No renewals were saved.', $agreementId)
                    );
                }
            }
            $connection->commit();
            return $successors;
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }
    }

    private function lockPredecessors(AdapterInterface $connection, string $table, array $agreementIds): array
    {
        $customers = [];
        foreach ($agreementIds as $agreementId) {
            $customerId = $connection->fetchOne(
                $connection->select()->from($table, ['customer_id'])->where('agreement_id = ?', $agreementId)
            );
            if (!$customerId) {
                throw new LocalizedException(
                    __('Agreement #%1 is no longer available as an individual agreement.', $agreementId)
                );
            }
            $customers[$agreementId] = (int) $customerId;
        }

        // Match the manager's customer-first lock order, then lock each record type by primary key.
        foreach ($this->orderedUniqueIds($customers) as $customerId) {
            $customer = $connection->fetchOne(
                $connection->select()->from($this->resource->getTableName('customer_entity'), ['entity_id'])
                    ->where('entity_id = ?', $customerId)->forUpdate()
            );
            if ($customer === false) {
                throw new LocalizedException(__('Customer #%1 no longer exists.', $customerId));
            }
        }

        $agreements = [];
        $products = [];
        foreach ($customers as $agreementId => $customerId) {
            $row = $connection->fetchRow(
                $connection->select()->from($table)->where('agreement_id = ?', $agreementId)->forUpdate()
            );
            if (!$row || (int) $row['customer_id'] !== $customerId || !$this->canSchedule($row, gmdate('Y-m-d H:i:s'))) {
                throw new LocalizedException(__('Agreement #%1 is unavailable for renewal. Review it again.', $agreementId));
            }
            $agreements[$agreementId] = $row;
            $products[$agreementId] = (int) $row['product_id'];
        }

        $skus = [];
        foreach ($this->orderedUniqueIds($products) as $productId) {
            $sku = $connection->fetchOne(
                $connection->select()->from($this->resource->getTableName('catalog_product_entity'), ['sku'])
                    ->where('entity_id = ?', $productId)->forUpdate()
            );
            if ($sku === false) {
                throw new LocalizedException(__('Product #%1 no longer exists.', $productId));
            }
            $skus[$productId] = (string) $sku;
        }
        foreach ($agreements as $agreementId => $row) {
            $agreements[$agreementId]['sku'] = $skus[(int) $row['product_id']];
        }

        return $agreements;
    }

    private function orderedUniqueIds(array $ids): array
    {
        $unique = array_unique($ids);
        sort($unique, SORT_NUMERIC);
        return $unique;
    }

    private function linkSuccessor(
        AdapterInterface $connection,
        string $table,
        array $row,
        array $input,
        int $newId
    ): void {
        $agreementId = (int) $row['agreement_id'];
        $linked = $connection->update($table, ['renews_id' => $agreementId], [
            'agreement_id = ?' => $newId,
            'agreement_id <> ?' => $agreementId,
            'website_id = ?' => $input['website_id'],
            'customer_id = ?' => $input['customer_id'],
            'product_id = ?' => (int) $row['product_id'],
            'currency_code = ?' => $input['currency_code'],
            'min_qty = ?' => $input['min_qty'],
            'starts_at = ?' => $row['ends_at'],
            'revoked_at IS NULL',
            'external_source IS NULL',
            'renews_id IS NULL'
        ]);
        if ($linked !== 1) {
            throw new LocalizedException(__('The renewal scope could not be verified. No renewal was saved.'));
        }
    }

    private function identifyAgreement(int $agreementId, LocalizedException $exception): LocalizedException
    {
        return new LocalizedException(
            __('Agreement #%1 could not be renewed. %2', $agreementId, $exception->getMessage()),
            $exception
        );
    }

    private function assertReviewable(array $row, string $expectedSnapshot): void
    {
        if (!$this->canSchedule($row, gmdate('Y-m-d H:i:s'))) {
            throw new LocalizedException(__('This agreement is unavailable for renewal. Review the agreement again.'));
        }
        if (!hash_equals($this->snapshot($row), $expectedSnapshot)) {
            throw new LocalizedException(__('The agreement or exact product SKU has changed. Review it again before scheduling.'));
        }
    }

    private function successor(array $row, array $changes): array
    {
        if (array_diff(array_keys($changes), self::TERM_FIELDS)) {
            throw new LocalizedException(__('The scope of a renewal must match the previous agreement.'));
        }
        return $this->validator->validate(
            array_intersect_key($row, array_flip(self::SCOPE_FIELDS)) + ['starts_at' => $row['ends_at']] + $changes
        );
    }
}
