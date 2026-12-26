<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Agreement;

use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

class Replacement
{
    private const CONTRACT_FIELDS = [
        'agreement_id', 'website_id', 'customer_id', 'product_id', 'sku', 'currency_code',
        'min_qty', 'price_type', 'price_value', 'starts_at', 'ends_at', 'reference'
    ];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly AgreementManager $manager,
        private readonly InputValidator $validator
    ) {
    }

    /** Bind the reviewed contract and current exact SKU to the replacement confirmation. */
    public function snapshot(array $agreement): string
    {
        $contract = [];
        foreach (self::CONTRACT_FIELDS as $field) {
            $contract[$field] = (string) ($agreement[$field] ?? '');
        }
        return hash('sha256', json_encode($contract, JSON_THROW_ON_ERROR));
    }

    /** Replace an unrevoked contract without exposing a committed gap in coverage. */
    public function replace(int $agreementId, array $changes, int $actorId, string $expectedSnapshot): int
    {
        $this->validator->validateId($agreementId, 'agreement_id');
        $this->validator->validateActor($actorId);
        if ($actorId <= 0) {
            throw new LocalizedException(__('Sign in to the Admin again before replacing an agreement.'));
        }
        if (array_diff(array_keys($changes), ['price_type', 'price_value'])
            || !preg_match('/\A[a-f0-9]{64}\z/', $expectedSnapshot)
        ) {
            throw new LocalizedException(__('Review the original agreement before replacing its price.'));
        }

        $connection = $this->resource->getConnection();
        if ($connection->getTransactionLevel() !== 0) {
            throw new LocalizedException(__('A replacement must run in its own transaction. Try again.'));
        }
        $table = $this->resource->getTableName(AgreementManager::TABLE_NAME);
        $connection->beginTransaction();
        try {
            $previous = $connection->fetchRow(
                $connection->select()->from($table)->where('agreement_id = ?', $agreementId)
            );
            if (!$previous) {
                throw new LocalizedException(__('The agreement no longer exists.'));
            }
            if (isset($previous['price_list_id'])) {
                throw new LocalizedException(__('Submit a new price list revision to change this price.'));
            }
            // Match the manager's customer-first lock order before locking the contract and product.
            $customer = $connection->fetchOne(
                $connection->select()->from($this->resource->getTableName('customer_entity'), ['entity_id'])
                    ->where('entity_id = ?', (int) $previous['customer_id'])->forUpdate()
            );
            if ($customer === false) {
                throw new LocalizedException(__('The agreement customer no longer exists.'));
            }
            $previous = $connection->fetchRow(
                $connection->select()->from($table)->where('agreement_id = ?', $agreementId)->forUpdate()
            );
            if (!$previous || !empty($previous['revoked_at'])
                || (!empty($previous['ends_at']) && $previous['ends_at'] <= gmdate('Y-m-d H:i:s'))
            ) {
                throw new LocalizedException(__('This agreement is revoked or expired. Refresh the list before continuing.'));
            }
            if (isset($previous['external_source'])) {
                throw new LocalizedException(__('Use the external pricing source to update this agreement.'));
            }
            $sku = $connection->fetchOne(
                $connection->select()->from($this->resource->getTableName('catalog_product_entity'), ['sku'])
                    ->where('entity_id = ?', (int) $previous['product_id'])->forUpdate()
            );
            if ($sku === false) {
                throw new LocalizedException(__('The agreement product no longer exists.'));
            }
            $previous['sku'] = (string) $sku;
            if (!hash_equals($this->snapshot($previous), $expectedSnapshot)) {
                throw new LocalizedException(__('The agreement or exact product SKU has changed. Review it again before replacing the price.'));
            }
            $input = array_intersect_key($previous, array_flip([
                'website_id', 'customer_id', 'sku', 'currency_code', 'min_qty', 'starts_at', 'ends_at', 'reference'
            ]));
            $input['price_type'] = $changes['price_type'] ?? null;
            $input['price_value'] = $changes['price_value'] ?? null;
            $updated = $connection->update(
                $table,
                ['revoked_at' => gmdate('Y-m-d H:i:s'), 'revoked_by' => $actorId],
                ['agreement_id = ?' => $agreementId, 'revoked_at IS NULL']
            );
            if ($updated !== 1) {
                throw new LocalizedException(__('The agreement was already changed. Refresh the list before continuing.'));
            }
            $newId = $this->manager->create($input, $actorId);
            $links = ['replaces_id' => $agreementId];
            if (isset($previous['renews_id'])) {
                $links['renews_id'] = (int)$previous['renews_id'];
            }
            $linked = $connection->update($table, $links, [
                'agreement_id = ?' => $newId,
                'agreement_id <> ?' => $agreementId,
                'website_id = ?' => (int) $previous['website_id'],
                'customer_id = ?' => (int) $previous['customer_id'],
                'product_id = ?' => (int) $previous['product_id'],
                'currency_code = ?' => $previous['currency_code'],
                'min_qty = ?' => $previous['min_qty'],
                'revoked_at IS NULL',
                'replaces_id IS NULL'
            ]);
            if ($linked !== 1) {
                throw new LocalizedException(__('The replacement scope could not be verified. No agreement was changed.'));
            }
            // A scheduled successor follows a price correction to its predecessor.
            $successors = $connection->update($table, ['renews_id' => $newId], [
                'renews_id = ?' => $agreementId, 'revoked_at IS NULL'
            ]);
            if ($successors > 1) {
                throw new LocalizedException(__('More than one renewal was found. Review the agreement history.'));
            }
            $connection->commit();
            return $newId;
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }
    }
}
