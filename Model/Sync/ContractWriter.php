<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Sync;

use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/** Serialize deliveries by opaque external key, then use the agreement manager for normal pricing constraints. */
class ContractWriter
{
    public const TABLE = 'kramkit_price_sync';
    public const SOURCES = 'kramkit_customer_pricing/integration/sources';

    public function __construct(
        private readonly ResourceConnection $resources,
        private readonly ScopeConfigInterface $config,
        private readonly StoreManagerInterface $stores,
        private readonly Revision $revisions,
        private readonly AgreementManager $agreements
    ) {
    }

    public function status(array $identity, int $actorType = 0, int $actorId = 0): Receipt
    {
        $key = $this->revisions->key($identity);
        $this->checkSource($key, $actorType, $actorId);
        $state = $this->read($this->resources->getConnection(), $key, false);
        if (!$state) {
            throw new NoSuchEntityException(__('No revision has been accepted for this external key.'));
        }
        return new Receipt($state, 'current');
    }

    /** All events in a file commit together. A preview takes the same locks then rolls back. */
    public function deliver(array $events, bool $apply, int $actorType = 0, int $actorId = 0): array
    {
        $db = $this->resources->getConnection();
        if (!$events || $db->getTransactionLevel() !== 0) {
            throw new LocalizedException(__('Delivery requires events and a separate transaction.'));
        }
        $receipts = [];
        $seen = [];
        $db->beginTransaction();
        try {
            foreach ($events as $index => $event) {
                $delivery = $this->revisions->parse($event);
                // Each committed file must be replayable as a whole without an earlier revision becoming stale.
                $identity = implode(':', $delivery['key']);
                if (isset($seen[$identity])) {
                    throw new LocalizedException(__('Send each website, source and external key only once per file.'));
                }
                $seen[$identity] = true;
                $this->checkSource($delivery['key'], $actorType, $actorId);
                $receipts[] = $this->write($db, $delivery, $actorType, $actorId);
                if ($db->getTransactionLevel() !== 1) {
                    throw new LocalizedException(__('The delivery transaction was interrupted.'));
                }
            }
            if ($apply) {
                $db->commit();
            } else {
                $db->rollBack();
            }
            return $receipts;
        } catch (\Throwable $error) {
            if ($db->getTransactionLevel() > 0) {
                $db->rollBack();
            }
            if ($error instanceof LocalizedException && count($events) > 1) {
                throw new LocalizedException(__('Event %1 failed. %2', $index + 1, $error->getMessage()), $error);
            }
            throw $error;
        }
    }

    private function checkSource(array $key, int $actorType, int $actorId): void
    {
        $id = $key['website_id'];
        $this->stores->getWebsite($id);
        $sources = (string)$this->config->getValue(self::SOURCES, ScopeInterface::SCOPE_WEBSITE, $id);
        $grant = $key['external_source'];
        if ($actorType === UserContextInterface::USER_TYPE_INTEGRATION) {
            $grant .= ':' . $actorId;
        }
        if (!in_array($grant, array_map('trim', explode(',', $sources)), true)) {
            throw new LocalizedException(__('The external pricing source is not enabled for this website.'));
        }
    }

    private function read(AdapterInterface $db, array $key, bool $lock): array|false
    {
        $select = $db->select()->from($this->resources->getTableName(self::TABLE));
        foreach ($key as $column => $value) {
            $select->where($column . ' = ?', $value);
        }
        return $db->fetchRow($select->forUpdate($lock));
    }

    private function write(AdapterInterface $db, array $delivery, int $actorType, int $actorId): Receipt
    {
        $table = $this->resources->getTableName(self::TABLE);
        $key = $delivery['key'];
        $state = [
            'revision' => $delivery['revision'],
            'operation' => $delivery['operation'],
            'fingerprint' => $delivery['fingerprint'],
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ];
        // Reserve a missing key with revision zero. On duplicate, only assign its existing primary key.
        $db->insertOnDuplicate($table, $key + ['revision' => 0] + $state, ['website_id']);
        $current = $this->read($db, $key, true);
        if (!$current) {
            throw new LocalizedException(__('The external pricing key could not be locked.'));
        }
        if ($this->revisions->isReplay($delivery, $current)) {
            return new Receipt($current, 'replayed');
        }
        $id = isset($current['agreement_id']) ? (int)$current['agreement_id'] : null;
        $previous = null;
        $contracts = $this->resources->getTableName(AgreementManager::TABLE_NAME);
        $where = [
            'website_id = ?' => $key['website_id'],
            'external_source = ?' => $key['external_source'],
            'external_id = ?' => $key['external_id'],
        ];
        if ($id !== null) {
            $previous = $db->fetchRow($db->select()->from($contracts)->where('agreement_id = ?', $id)->forUpdate());
            if (!$previous || $previous['external_id'] !== $key['external_id']
                || $previous['external_source'] !== $key['external_source']
                || (int)$previous['website_id'] !== $key['website_id']
            ) {
                throw new LocalizedException(__('The linked agreement is missing. Review the original customer and product.'));
            }
            if ($current['operation'] === 'upsert') {
                $updated = $db->update($contracts, [
                    'revoked_at' => gmdate('Y-m-d H:i:s'), 'revoked_by' => 0,
                ], $where + ['agreement_id = ?' => $id, 'revoked_at IS NULL']);
                if ($updated !== 1) {
                    throw new LocalizedException(__('The linked agreement changed outside this delivery.'));
                }
            }
        }
        if ($delivery['operation'] === 'upsert') {
            $now = gmdate('Y-m-d H:i:s');
            $terms = $delivery['terms'];
            if ($terms['ends_at'] !== null && $terms['ends_at'] <= $now) {
                throw new LocalizedException(__('An updated agreement must have a future end or no end date.'));
            }
            if ($previous && $current['operation'] === 'upsert'
                && (!$previous['starts_at'] || $previous['starts_at'] <= $now)
                && (!$previous['ends_at'] || $previous['ends_at'] > $now)
                && $terms['starts_at'] !== null && $terms['starts_at'] > $now
            ) {
                throw new LocalizedException(__('A future start would interrupt an active agreement. Use an adjacent window with a new key.'));
            }
            $newId = $this->agreements->create($delivery['terms'], 0);
            $conditions = ['agreement_id = ?' => $newId, 'external_source IS NULL', 'revoked_at IS NULL'];
            if ($previous) {
                $conditions['customer_id = ?'] = (int)$previous['customer_id'];
                $conditions['product_id = ?'] = (int)$previous['product_id'];
            }
            $linked = $db->update($contracts, [
                'external_source' => $key['external_source'], 'external_id' => $key['external_id'],
                'external_revision' => $state['revision'], 'replaces_id' => $id,
            ], $conditions);
            if ($linked !== 1) {
                throw new LocalizedException(__('An external key cannot move to a different buyer or product.'));
            }
            $id = $newId;
        }
        $state['agreement_id'] = $id;
        $state['updated_at'] = gmdate('Y-m-d H:i:s');
        if ($db->update($table, $state, $where + ['revision = ?' => (int)$current['revision']]) !== 1) {
            throw new LocalizedException(__('The external pricing revision could not be saved.'));
        }
        return new Receipt($state, 'applied');
    }
}
