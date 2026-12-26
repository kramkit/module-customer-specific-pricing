<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model;

use KramKit\CustomerSpecificPricing\Model\Agreement\InputValidator;
use Magento\Catalog\Model\Product\Type;
use Magento\Customer\Model\Config\Share;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;
use Throwable;

class AgreementManager
{
    public const TABLE_NAME = 'kramkit_customer_price';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $storeManager,
        private readonly Share $customerSharing,
        private readonly InputValidator $validator
    ) {
    }

    public function create(array $input, int $actorId): int
    {
        $agreement = $this->validator->validate($input);
        $this->validator->validateActor($actorId);
        $this->validateCurrency($agreement['website_id'], $agreement['currency_code']);

        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE_NAME);
        // Batch callers own an existing transaction and decide when to commit or roll it back.
        $ownsTransaction = $connection->getTransactionLevel() === 0;
        if ($ownsTransaction) {
            $connection->beginTransaction();
        }
        try {
            $this->lockCustomer($connection, $agreement['customer_id'], $agreement['website_id']);
            $agreement['product_id'] = $this->lockProduct($connection, $agreement['sku'], $agreement['website_id']);
            unset($agreement['sku']);
            $this->assertNoOverlap($connection, $table, $agreement);

            $agreement['created_at'] = gmdate('Y-m-d H:i:s');
            $agreement['created_by'] = $actorId;
            $connection->insert($table, $agreement);
            $agreementId = (int) $connection->lastInsertId($table);
            if ($ownsTransaction) {
                $connection->commit();
            }

            return $agreementId;
        } catch (Throwable $exception) {
            if ($ownsTransaction) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }

    public function revoke(int $agreementId, int $actorId): void
    {
        $this->validator->validateId($agreementId, 'agreement_id');
        $this->validator->validateActor($actorId);

        $updated = $this->resource->getConnection()->update(
            $this->resource->getTableName(self::TABLE_NAME),
            ['revoked_at' => gmdate('Y-m-d H:i:s'), 'revoked_by' => $actorId],
            ['agreement_id = ?' => $agreementId, 'revoked_at IS NULL', 'external_source IS NULL', 'price_list_id IS NULL']
        );
        if ($updated !== 1) {
            throw new LocalizedException(__('The agreement is missing, revoked or managed by an external source.'));
        }
    }

    /** Show upcoming expirations first when an expiry window is selected. */
    public function search(array $filters = [], int $limit = 50, int $offset = 0, ?int $timestamp = null): array
    {
        if ($limit < 1 || $offset < 0) {
            throw new LocalizedException(__('Enter a positive agreement search limit and a nonnegative offset.'));
        }

        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from(['agreement' => $this->resource->getTableName(self::TABLE_NAME)])
            ->joinInner(
                ['product' => $this->resource->getTableName('catalog_product_entity')],
                'product.entity_id = agreement.product_id',
                ['sku']
            )
            ->joinLeft(
                ['successor' => $this->resource->getTableName(self::TABLE_NAME)],
                'successor.renews_id = agreement.agreement_id AND successor.renews_id > 0'
                . ' AND successor.revoked_at IS NULL',
                ['current_successor_id' => 'agreement_id']
            )
            ->limit($limit, $offset);

        $status = array_key_exists('agreement_status', $filters) ? $filters['agreement_status'] : '';
        if (!in_array($status, ['', 'current', 'scheduled', 'expired', 'revoked'], true)) {
            throw new LocalizedException(__('Choose a valid agreement status.'));
        }
        $days = $filters['expires_within'] ?? null;
        if (array_key_exists('expires_within', $filters) && !in_array($days, [7, 30, 90, '7', '30', '90'], true)) {
            throw new LocalizedException(__('Choose an expiry window of 7, 30 or 90 days.'));
        }
        if ($days !== null && !in_array($status, ['', 'current'], true)) {
            throw new LocalizedException(__('Upcoming expiry applies to agreements in their active window.'));
        }
        unset($filters['agreement_status'], $filters['expires_within']);

        if ($status !== '' || $days !== null) {
            $timestamp ??= time();
            $now = gmdate('Y-m-d H:i:s', $timestamp);
            $select->where($status === 'revoked' ? 'agreement.revoked_at IS NOT NULL' : 'agreement.revoked_at IS NULL');
            if ($days !== null) {
                $select->where('agreement.starts_at IS NULL OR agreement.starts_at <= ?', $now)
                    ->where('agreement.ends_at > ?', $now)
                    ->where('agreement.ends_at <= ?', gmdate('Y-m-d H:i:s', $timestamp + 86400 * (int) $days))
                    ->order('agreement.ends_at ASC');
            } else {
                match ($status) {
                    'current' => $select->where('agreement.starts_at IS NULL OR agreement.starts_at <= ?', $now)
                        ->where('agreement.ends_at IS NULL OR agreement.ends_at > ?', $now),
                    'scheduled' => $select->where('agreement.starts_at > ?', $now)
                        ->where('agreement.ends_at IS NULL OR agreement.ends_at > ?', $now),
                    'expired' => $select->where('agreement.ends_at <= ?', $now),
                    'revoked' => null
                };
            }
        }
        $select->order('agreement.agreement_id DESC');
        foreach ($filters as $field => $value) {
            match ($field) {
                'agreement_id', 'website_id', 'customer_id' => $select->where(
                    'agreement.' . $field . ' = ?',
                    $this->validator->validateId($value, $field)
                ),
                'sku' => $this->whereExactSku($select, $this->validator->validateSku($value)),
                'agreement_ownership' => match ($value) {
                    'manual' => $select->where('agreement.external_source IS NULL'),
                    'external' => $select->where('agreement.external_source IS NOT NULL'),
                    default => throw new LocalizedException(__('Choose valid agreement ownership.'))
                },
                default => throw new LocalizedException(__('An agreement search filter is invalid.'))
            };
        }

        $select->where('agreement.price_list_id IS NULL');
        return $connection->fetchAll($select);
    }

    private function validateCurrency(int $websiteId, string $currencyCode): void
    {
        try {
            $baseCurrency = $this->storeManager->getWebsite($websiteId)->getBaseCurrencyCode();
        } catch (NoSuchEntityException) {
            throw new LocalizedException(__('The selected website does not exist.'));
        }

        if ($baseCurrency !== $currencyCode) {
            throw new LocalizedException(__('The currency code must match the website base currency.'));
        }
    }

    private function lockCustomer(AdapterInterface $connection, int $customerId, int $websiteId): void
    {
        // The customer row serializes creation even when the agreement scope has no rows yet.
        $customer = $connection->fetchRow(
            $connection->select()
                ->from($this->resource->getTableName('customer_entity'), ['website_id'])
                ->where('entity_id = ?', $customerId)
                ->forUpdate()
        );
        if ($customer === false) {
            throw new LocalizedException(__('The selected customer does not exist.'));
        }

        if ((int) $customer['website_id'] !== $websiteId && !$this->customerSharing->isGlobalScope()) {
            throw new LocalizedException(__('The selected customer does not belong to the website.'));
        }
    }

    private function lockProduct(AdapterInterface $connection, string $sku, int $websiteId): int
    {
        $select = $connection->select()
            ->from(
                ['product' => $this->resource->getTableName('catalog_product_entity')],
                ['entity_id', 'type_id', 'has_options']
            )
            ->limit(2)
            ->forUpdate();
        $products = $connection->fetchAll($this->whereExactSku($select, $sku));
        if (count($products) !== 1) {
            throw new LocalizedException(__('The exact SKU must identify a single product.'));
        }

        $product = $products[0];
        if (!in_array($product['type_id'], [Type::TYPE_SIMPLE, Type::TYPE_VIRTUAL], true)) {
            throw new LocalizedException(__('Select a simple or virtual product.'));
        }

        $productId = (int) $product['entity_id'];
        $websiteLink = $connection->fetchOne(
            $connection->select()
                ->from($this->resource->getTableName('catalog_product_website'), ['product_id'])
                ->where('product_id = ?', $productId)
                ->where('website_id = ?', $websiteId)
                ->forUpdate()
        );
        if ($websiteLink === false) {
            throw new LocalizedException(__('The product is not assigned to the selected website.'));
        }

        $option = $connection->fetchOne(
            $connection->select()
                ->from($this->resource->getTableName('catalog_product_option'), ['option_id'])
                ->where('product_id = ?', $productId)
                ->limit(1)
                ->forUpdate()
        );
        if ((int) $product['has_options'] !== 0 || $option !== false) {
            throw new LocalizedException(__('Select a product without customizable options.'));
        }

        return $productId;
    }

    private function assertNoOverlap(AdapterInterface $connection, string $table, array $agreement): void
    {
        $select = $connection->select()
            ->from($table, ['agreement_id'])
            ->where('website_id = ?', $agreement['website_id'])
            ->where('customer_id = ?', $agreement['customer_id'])
            ->where('product_id = ?', $agreement['product_id'])
            ->where('revoked_at IS NULL')
            ->where('min_qty = ?', $agreement['min_qty'])
            ->limit(1)
            ->forUpdate();

        if ($agreement['starts_at'] !== null) {
            $select->where('ends_at IS NULL OR ends_at > ?', $agreement['starts_at']);
        }
        if ($agreement['ends_at'] !== null) {
            $select->where('starts_at IS NULL OR starts_at < ?', $agreement['ends_at']);
        }

        if ($connection->fetchOne($select) !== false) {
            throw new LocalizedException(
                __('An agreement already overlaps this period at the same minimum quantity.')
            );
        }
    }

    private function whereExactSku(Select $select, string $sku): Select
    {
        return $select->where('product.sku = ?', $sku)
            ->where('CAST(product.sku AS BINARY) = CAST(? AS BINARY)', $sku);
    }
}
