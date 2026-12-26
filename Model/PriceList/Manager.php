<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\PriceList;

use KramKit\CustomerSpecificPricing\Model\Agreement\InputValidator;
use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;

/** A proposed revision has no pricing effect until a different administrator publishes it. */
class Manager
{
    public const HEADER = 'kramkit_price_list';
    public const MEMBER = 'kramkit_price_list_member';
    private const SCOPE = 'kramkit_price_list_scope';

    public function __construct(
        private readonly ResourceConnection $resources,
        private readonly Definition $definition,
        private readonly Changes $changes,
        private readonly Catalog $catalog,
        private readonly InputValidator $validator
    ) {
    }

    public function search(
        int $page,
        ?int $websiteId = null,
        ?string $code = null,
        ?int $customerId = null,
        ?string $sku = null,
        ?string $status = null
    ): array {
        if ($page < 1 || $page > 10000) {
            throw new LocalizedException(__('Choose a valid page.'));
        }
        $db = $this->resources->getConnection();
        $select = $db->select()->from(['h' => $this->resources->getTableName(self::HEADER)])
            ->order('list_id DESC')->limit(26, 25 * ($page - 1));
        if ($websiteId !== null) {
            $select->where('website_id = ?', $this->validator->validateId($websiteId, 'website_id'));
        }
        if ($code !== null && $code !== '') {
            if (!preg_match('/\A[a-z0-9][a-z0-9_-]{0,31}\z/', $code)) {
                throw new LocalizedException(__('Enter an exact lowercase list code.'));
            }
            $select->where('code = ?', $code);
        }
        if ($customerId !== null) {
            $members = $db->select()->from(['m' => $this->resources->getTableName(self::MEMBER)], ['list_id'])
                ->where('m.list_id = h.list_id')
                ->where('m.customer_id = ?', $this->validator->validateId($customerId, 'customer_id'));
            $select->where('EXISTS (' . $members . ')');
        }
        if ($sku !== null && $sku !== '') {
            $this->validator->validateSku($sku);
            $terms = $db->select()->from(['a' => $this->resources->getTableName(AgreementManager::TABLE_NAME)], ['agreement_id'])
                ->where('a.price_list_id = h.list_id')->where('a.list_sku = ?', $sku)
                ->where('CAST(a.list_sku AS BINARY) = CAST(? AS BINARY)', $sku);
            $select->where('EXISTS (' . $terms . ')');
        }
        if ($status !== null && $status !== '') {
            if (!in_array($status, ['pending', 'active', 'superseded', 'rejected', 'retired'], true)) {
                throw new LocalizedException(__('Select a valid price list status.'));
            }
            $select->where('h.status = ?', $status);
        }
        return $db->fetchAll($select);
    }

    public function detail(int $listId): array
    {
        return $this->review($this->header($listId), false);
    }

    public function submit(array $input, int $actorId): int
    {
        $this->validator->validateId($actorId, 'actor_id');
        $data = $this->definition->normalize($input);
        return $this->transaction(function (AdapterInterface $db) use ($data, $actorId): int {
            $websiteId = $data['website_id'];
            $scope = $this->scope($db, $websiteId, $data['code']);
            if ($scope['pending'] !== 0) {
                throw new LocalizedException(__('Review the pending revision before submitting another one.'));
            }
            if ($scope['active'] !== $data['previous_id']) {
                throw new LocalizedException(__('The active revision changed. Start from the current price list.'));
            }
            if ($scope['active'] && $this->header($scope['active'], true)['currency_code'] !== $data['currency_code']) {
                throw new LocalizedException(__('Retire the current list before changing its currency.'));
            }
            $ids = $this->catalog->validate($data, true);
            $now = gmdate('Y-m-d H:i:s');
            $table = $this->resources->getTableName(self::HEADER);
            $db->insert($table, [
                'website_id' => $websiteId,
                'code' => $data['code'],
                'name' => $data['name'],
                'currency_code' => $data['currency_code'],
                'revision' => $scope['revision'] + 1,
                'previous_id' => $scope['active'] ?: null,
                'member_count' => count($data['customer_ids']),
                'row_count' => count($data['rows']),
                'status' => 'pending',
                'created_at' => $now,
                'created_by' => $actorId,
            ]);
            $listId = (int)$db->lastInsertId($table);
            $db->insertMultiple($this->resources->getTableName(self::MEMBER), array_map(
                static fn (int $id): array => ['list_id' => $listId, 'customer_id' => $id],
                $data['customer_ids']
            ));
            $rows = [];
            foreach ($data['rows'] as $row) {
                $sku = $row['sku'];
                unset($row['sku']);
                $rows[] = $row + [
                    'website_id' => $websiteId, 'currency_code' => $data['currency_code'],
                    'price_list_id' => $listId, 'list_sku' => $sku, 'product_id' => $ids[$sku],
                    'created_at' => $now, 'created_by' => $actorId,
                ];
            }
            foreach (array_chunk($rows, 250) as $chunk) {
                $db->insertMultiple($this->resources->getTableName(AgreementManager::TABLE_NAME), $chunk);
            }
            $db->update($this->resources->getTableName(self::SCOPE), ['revision' => $scope['revision'] + 1], [
                'website_id = ?' => $websiteId, 'code = ?' => $data['code'],
            ]);
            return $listId;
        });
    }

    public function decide(
        int $listId,
        string $action,
        int $actorId,
        string $snapshot,
        bool $approveIncrease = false
    ): void {
        $this->validator->validateId($actorId, 'actor_id');
        if (!in_array($action, ['publish', 'reject', 'retire'], true)) {
            throw new LocalizedException(__('Select a valid price list decision.'));
        }
        $key = $this->header($listId);
        $this->transaction(function (AdapterInterface $db) use (
            $key, $listId, $action, $actorId, $snapshot, $approveIncrease
        ): void {
            $scope = $this->scope($db, (int)$key['website_id'], $key['code']);
            $expected = $action === 'retire' ? 'active' : 'pending';
            if ($scope[$expected] !== $listId) {
                throw new LocalizedException(__('The price list has already changed. Refresh its history.'));
            }
            $review = $this->review($this->header($listId, true), true);
            if (!hash_equals($review['snapshot'], $snapshot)) {
                throw new LocalizedException(__('The reviewed price list has changed. Review the current revision.'));
            }
            $now = gmdate('Y-m-d H:i:s');
            if ($action === 'retire') {
                $this->transition($db, $listId, 'active', [
                    'status' => 'retired', 'retired_at' => $now, 'retired_by' => $actorId,
                ]);
                return;
            }
            if ((int)$review['created_by'] === $actorId) {
                throw new LocalizedException(__('Another administrator must review this price list.'));
            }
            if ($action === 'publish') {
                if (!$review['can_publish'] || (int)$review['previous_id'] !== $scope['active']) {
                    throw new LocalizedException(__('The active list, products, customers or currency changed. Submit a fresh revision.'));
                }
                if (($review['changes']['higher_rows'] || $review['changes']['removed_customers']) && !$approveIncrease) {
                    throw new LocalizedException(__('Acknowledge possible price increases and removed customers before publication.'));
                }
                if ($scope['active']) {
                    $this->transition($db, $scope['active'], 'active', ['status' => 'superseded']);
                }
            }
            $this->transition($db, $listId, 'pending', [
                'status' => $action === 'publish' ? 'active' : 'rejected',
                'reviewed_at' => $now, 'reviewed_by' => $actorId,
            ]);
        });
    }

    private function review(array $header, bool $lock): array
    {
        $data = $header + $this->contents((int)$header['list_id'], $lock);
        $previous = $header['previous_id']
            ? $this->contents((int)$header['previous_id'], $lock)
            : ['customer_ids' => [], 'rows' => []];
        $data['changes'] = $this->changes->compare(
            $previous['customer_ids'], $previous['rows'], $data['customer_ids'], $data['rows']
        );
        $data['snapshot'] = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        $data['can_publish'] = $header['status'] === 'pending'
            && count($data['customer_ids']) === (int)$header['member_count']
            && count($data['rows']) === (int)$header['row_count'];
        if ($data['can_publish']) {
            try {
                if ($header['previous_id'] && $this->header((int)$header['previous_id'], $lock)['status'] !== 'active') {
                    throw new LocalizedException(__('The previous revision is no longer active. Reject this draft and start a new revision.'));
                }
                $this->catalog->validate($data, $lock);
            } catch (LocalizedException $error) {
                $data['can_publish'] = false;
                $data['validation_error'] = $error->getMessage();
            }
        }
        return $data;
    }

    private function contents(int $id, bool $lock): array
    {
        $db = $this->resources->getConnection();
        $customers = $db->fetchCol($db->select()->from($this->resources->getTableName(self::MEMBER), ['customer_id'])
            ->where('list_id = ?', $id)->order('customer_id ASC')->forUpdate($lock));
        $rows = $db->fetchAll($db->select()->from($this->resources->getTableName(AgreementManager::TABLE_NAME), [
            'agreement_id', 'product_id', 'sku' => 'list_sku', 'min_qty', 'price_type', 'price_value',
            'starts_at', 'ends_at', 'reference',
        ])->where('price_list_id = ?', $id)->where('customer_id IS NULL')->where('revoked_at IS NULL')
            ->order('agreement_id ASC')->forUpdate($lock));
        return ['customer_ids' => array_map('intval', $customers), 'rows' => $rows];
    }

    private function header(int $id, bool $lock = false): array
    {
        $this->validator->validateId($id, 'list_id');
        $db = $this->resources->getConnection();
        $row = $db->fetchRow($db->select()->from($this->resources->getTableName(self::HEADER))
            ->where('list_id = ?', $id)->forUpdate($lock));
        if (!$row) {
            throw new NoSuchEntityException(__('The shared price list does not exist.'));
        }
        return $row;
    }

    /** Serialize changes for one website and code, including its first revision. */
    private function scope(AdapterInterface $db, int $websiteId, string $code): array
    {
        $table = $this->resources->getTableName(self::SCOPE);
        $db->insertOnDuplicate($table, ['website_id' => $websiteId, 'code' => $code], ['website_id']);
        $revision = $db->fetchOne($db->select()->from($table, ['revision'])
            ->where('website_id = ?', $websiteId)->where('code = ?', $code)->forUpdate());
        $rows = $db->fetchAll($db->select()->from($this->resources->getTableName(self::HEADER), ['list_id', 'status'])
            ->where('website_id = ?', $websiteId)->where('code = ?', $code)
            ->where('status IN (?)', ['active', 'pending'])->forUpdate());
        $scope = ['revision' => (int)$revision, 'active' => 0, 'pending' => 0];
        foreach ($rows as $row) {
            if ($scope[$row['status']]) {
                throw new LocalizedException(__('Multiple current revisions were found. Check the price list history.'));
            }
            $scope[$row['status']] = (int)$row['list_id'];
        }
        return $scope;
    }

    private function transition(AdapterInterface $db, int $id, string $from, array $fields): void
    {
        if ($db->update($this->resources->getTableName(self::HEADER), $fields, [
            'list_id = ?' => $id, 'status = ?' => $from,
        ]) !== 1) {
            throw new LocalizedException(__('The price list status changed. Review the current revision.'));
        }
    }

    private function transaction(callable $write): mixed
    {
        $db = $this->resources->getConnection();
        if ($db->getTransactionLevel() !== 0) {
            throw new LocalizedException(__('Price list changes require a separate transaction.'));
        }
        $db->beginTransaction();
        try {
            $result = $write($db);
            $db->commit();
            return $result;
        } catch (\Throwable $error) {
            if ($db->getTransactionLevel()) {
                $db->rollBack();
            }
            throw $error;
        }
    }
}
