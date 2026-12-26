<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\PriceList;

use KramKit\CustomerSpecificPricing\Model\Agreement\InputValidator;
use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use Magento\Catalog\Model\Product\Type;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;

class Demand
{
    private const LIMIT = 100;
    private const HEADERS = ['customer_id', 'sku', 'qty', 'occurrences'];

    public function __construct(
        private readonly ResourceConnection $resources,
        private readonly InputValidator $validator
    ) {
    }

    public function sample(string $csv): array
    {
        if (strlen($csv) > 32768 || !mb_check_encoding($csv, 'UTF-8')) {
            throw new LocalizedException(__('Enter a UTF-8 demand sample no larger than 32 KiB.'));
        }
        if (str_starts_with($csv, "\xEF\xBB\xBF")) {
            $csv = substr($csv, 3);
        }
        $lines = preg_split('/\r\n|\n|\r/', $csv, self::LIMIT + 3);
        if (end($lines) === '') {
            array_pop($lines);
        }
        if (!$lines || CsvLine::parse($lines[0], 1) !== self::HEADERS) {
            throw new LocalizedException(__('Start with the header customer_id,sku,qty,occurrences.'));
        }
        if (count($lines) < 2 || count($lines) > self::LIMIT + 1) {
            throw new LocalizedException(__('Enter between 1 and 100 demand rows.'));
        }

        $rows = [];
        foreach (array_slice($lines, 1) as $offset => $line) {
            $number = $offset + 2;
            $values = CsvLine::parse($line, $number);
            if (count($values) !== 4) {
                throw new LocalizedException(__('Enter exactly four fields on row %1.', $number));
            }
            [$customerId, $sku, $qty, $occurrences] = $values;
            try {
                $customerId = $this->validator->validateId($customerId, 'customer_id');
                $this->validator->validateSku($sku);
            } catch (LocalizedException) {
                throw new LocalizedException(__('Check the customer ID and exact SKU on row %1.', $number));
            }
            if (!preg_match('/\A[0-9]{1,8}(?:\.[0-9]{1,4})?\z/', $qty) || bccomp($qty, '0', 4) <= 0
                || !preg_match('/\A[1-9][0-9]{0,8}\z/', $occurrences)
            ) {
                throw new LocalizedException(__('Check the positive quantity and whole number of purchases on row %1.', $number));
            }
            $qty = bcadd($qty, '0', 4);
            $key = serialize([$customerId, $sku, $qty]);
            if (isset($rows[$key])) {
                throw new LocalizedException(__('Row %1 repeats a purchase. Combine its occurrences with the earlier row.', $number));
            }
            $rows[$key] = ['customer_id' => $customerId, 'sku' => $sku, 'qty' => $qty, 'occurrences' => (int)$occurrences];
        }
        return ['rows' => array_values($rows), 'truncated' => false];
    }

    /** Use actual line quantities, never historical paid prices or customer contact information. */
    public function history(array $context, int $days): array
    {
        $db = $this->resources->getConnection();
        $draft = $context['draft'];
        $ids = array_filter([(int)$draft['list_id'], (int)$draft['previous_id']]);
        $eligible = $db->select()->from(['term' => $this->resources->getTableName(AgreementManager::TABLE_NAME)], [])
            ->joinInner(['member' => $this->resources->getTableName(Manager::MEMBER)], 'member.list_id = term.price_list_id', [])
            ->where('term.price_list_id IN (?)', $ids)
            ->where('term.website_id = ?', (int)$draft['website_id'])
            ->where('term.revoked_at IS NULL');
        $items = $this->resources->getTableName('sales_order_item');
        // A configurable parent and its selected variant can record the same cancellation.
        $quantity = 'CASE WHEN p.item_id IS NULL THEN i.qty_ordered - COALESCE(i.qty_canceled, 0)'
            . ' ELSE p.qty_ordered - GREATEST(COALESCE(p.qty_canceled, 0), COALESCE(i.qty_canceled, 0)) END';
        $select = $db->select()->from(['o' => $this->resources->getTableName('sales_order')], ['customer_id'])
            ->joinInner(['i' => $items], 'i.order_id = o.entity_id', [
                'sku', 'qty' => new Expression($quantity)
            ])->joinLeft(['p' => $items], 'p.item_id = i.parent_item_id AND p.order_id = i.order_id'
                . ' AND p.parent_item_id IS NULL AND (p.store_id IS NULL OR p.store_id = o.store_id)', [])
            ->where('o.store_id = ?', $context['store_id'])
            ->where('o.state <> ?', Order::STATE_CANCELED)
            ->where('o.customer_is_guest = 0')->where('o.customer_id IS NOT NULL')
            ->where('o.created_at >= ?', gmdate('Y-m-d H:i:s', $context['at'] - $days * 86400))
            ->where('o.created_at <= ?', gmdate('Y-m-d H:i:s', $context['at']))
            ->where('i.store_id IS NULL OR i.store_id = o.store_id')
            ->where('i.product_type IN (?)', [Type::TYPE_SIMPLE, Type::TYPE_VIRTUAL])
            ->where('i.parent_item_id IS NULL OR p.product_type = ?', Configurable::TYPE_CODE)
            ->where($quantity . ' > 0')
            ->exists($eligible, 'member.customer_id = o.customer_id AND term.product_id = i.product_id'
                . ' AND CAST(term.list_sku AS BINARY) = CAST(i.sku AS BINARY)')
            ->order(['o.created_at DESC', 'o.entity_id DESC', 'i.item_id DESC'])->limit(self::LIMIT + 1);
        $lines = $db->fetchAll($select);
        $rows = [];
        // Keep the per-purchase quantity intact. Combining separate orders could unlock a false volume tier.
        foreach (array_slice($lines, 0, self::LIMIT) as $line) {
            $customer = (int)$line['customer_id'];
            $qty = bcadd((string)$line['qty'], '0', 4);
            $key = serialize([$customer, $line['sku'], $qty]);
            $rows[$key] ??= ['customer_id' => $customer, 'sku' => $line['sku'], 'qty' => $qty, 'occurrences' => 0];
            ++$rows[$key]['occurrences'];
        }
        return ['rows' => array_values($rows), 'truncated' => count($lines) > self::LIMIT];
    }
}
