<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Reminder;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\DuplicateException;

/** Claim a website once per UTC day, before calling the non-transactional mail transport. */
class Ledger
{
    private const TABLE = 'kramkit_price_digest';

    public function __construct(private readonly ResourceConnection $resources)
    {
    }

    public function latest(int $websiteId): ?array
    {
        $db = $this->resources->getConnection();
        $row = $db->fetchRow($db->select()->from($this->resources->getTableName(self::TABLE),
            ['delivery_day', 'started_at', 'status', 'row_count'])->where('website_id = ?', $websiteId));
        return $row ?: null;
    }

    public function claim(int $websiteId, int $timestamp, int $count): bool
    {
        $db = $this->resources->getConnection();
        if ($db->getTransactionLevel() !== 0 || $count < 1) {
            throw new \LogicException('A nonempty digest needs an independent delivery claim.');
        }
        $table = $this->resources->getTableName(self::TABLE);
        $values = [
            'delivery_day' => gmdate('Y-m-d', $timestamp),
            'started_at' => gmdate('Y-m-d H:i:s', $timestamp),
            'status' => 'claimed',
            'row_count' => $count,
        ];
        if ($db->update($table, $values, ['website_id = ?' => $websiteId, 'delivery_day < ?' => $values['delivery_day']])) {
            return true;
        }
        try {
            $db->insert($table, ['website_id' => $websiteId] + $values);
            return true;
        } catch (DuplicateException) {
            return false;
        }
    }

    public function finish(int $websiteId, int $timestamp, bool $submitted): void
    {
        $this->resources->getConnection()->update(
            $this->resources->getTableName(self::TABLE),
            ['status' => $submitted ? 'submitted' : 'failed'],
            ['website_id = ?' => $websiteId, 'delivery_day = ?' => gmdate('Y-m-d', $timestamp), 'status = ?' => 'claimed']
        );
    }
}
