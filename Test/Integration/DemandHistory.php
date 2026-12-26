<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Integration;

use KramKit\CustomerSpecificPricing\Model\PriceList\Forecast;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

/** Run only from the guarded price-book integration script, against two fresh test customers. */
final class DemandHistory
{
    public function __construct(
        private readonly ResourceConnection $resources,
        private readonly Forecast $forecast
    ) {
    }

    public function verify(
        int $draft,
        string $snapshot,
        int $store,
        int $buyer,
        int $departing,
        string $sku,
        int $product,
        callable $assert
    ): void {
        $db = $this->resources->getConnection();
        $orders = $this->resources->getTableName('sales_order');
        $items = $this->resources->getTableName('sales_order_item');
        $history = fn(int $days) => $this->forecast->run($draft, $snapshot, $store, 'history', $days, '');
        $sample = fn(string $lines) => $this->forecast->run(
            $draft, $snapshot, $store, 'sample', 30, "customer_id,sku,qty,occurrences\n" . $lines
        );
        $assert($history(90)['rows'] === [], 'The two test accounts start without matching purchases.');
        $expected = $sample("$buyer,$sku,6,2");
        $assert($expected['summary']['before'] === '120.0000' && $expected['summary']['after'] === '144.0000'
            && $expected['summary']['difference'] === '24.0000' && $expected['rows'][0]['after_source'] === 'other',
            'Two purchases of six never qualify for a ten-unit tier. The individual price limits the increase.');
        try {
            $sample("$buyer,$sku,6,2\n$buyer,EXCLUDED-" . bin2hex(random_bytes(6)) . ",2,1");
            throw new \RuntimeException('Unassigned SKU accepted.');
        } catch (LocalizedException) {
            $assert(true, 'A single unassigned SKU prevents the entire projection.');
        }

        $now = time();
        $insertOrder = static function (array $order = []) use ($db, $orders, $store, $buyer, $now): int {
            $db->insert($orders, $order + [
                'store_id' => $store, 'customer_id' => $buyer, 'customer_is_guest' => 0,
                'state' => 'processing', 'increment_id' => 'TEST-' . bin2hex(random_bytes(7)),
                'created_at' => gmdate('Y-m-d H:i:s', $now - 3600),
            ]);
            return (int)$db->lastInsertId();
        };
        $insertItem = static function (int $orderId, array $item = []) use ($db, $items, $store, $product, $sku): int {
            $db->insert($items, $item + [
                'order_id' => $orderId, 'store_id' => $store, 'product_id' => $product,
                'sku' => $sku, 'product_type' => 'simple', 'qty_ordered' => '6', 'qty_canceled' => null,
                'base_price' => '999.00',
            ]);
            return (int)$db->lastInsertId();
        };
        $insert = static fn(array $order = [], array $item = []) => $insertItem($insertOrder($order), $item);
        $parentItem = ['product_type' => 'configurable', 'product_id' => $product + 1, 'sku' => 'TEST-CONFIGURABLE'];
        $insertConfigurable = static function (array $parent = [], array $variant = [], array $order = []) use (
            $insertOrder, $insertItem, $parentItem
        ): void {
            $orderId = $insertOrder($order);
            $parentId = $insertItem($orderId, $parent + $parentItem);
            $insertItem($orderId, $variant + ['parent_item_id' => $parentId]);
        };
        $db->beginTransaction();
        try {
            $insert(['state' => 'canceled']);
            $insert(['store_id' => 0]);
            $insert(['customer_is_guest' => 1]);
            $insert(['customer_id' => null]);
            $insert(['created_at' => gmdate('Y-m-d H:i:s', $now + 86400)]);
            $insert(['created_at' => gmdate('Y-m-d H:i:s', $now - 91 * 86400)]);
            $insert([], ['product_id' => null]);
            $insert([], ['sku' => $sku . ' ']);
            $insert([], ['qty_canceled' => '6']);
            $insertConfigurable(['product_type' => 'bundle']);
            $insertConfigurable([], [], ['state' => 'canceled']);
            $insertConfigurable(['store_id' => 0], ['store_id' => 0], ['store_id' => 0]);
            $insertConfigurable(['store_id' => 0]);
            $insertConfigurable([], ['store_id' => 0]);
            $insertConfigurable([], ['product_id' => $product + 1]);
            $insertConfigurable(['product_id' => $product, 'sku' => $sku], ['sku' => $sku . ' ']);
            $insertConfigurable(['qty_canceled' => '6']);
            $insertConfigurable([], ['qty_canceled' => '6']);
            $insertConfigurable([], ['product_type' => 'downloadable']);
            $foreignParent = $insert([], $parentItem);
            $insert([], ['parent_item_id' => $foreignParent]);
            $orderId = $insertOrder();
            $bundle = $insertItem($orderId, ['product_type' => 'bundle']);
            $nestedParent = $insertItem($orderId, $parentItem + ['parent_item_id' => $bundle]);
            $insertItem($orderId, ['parent_item_id' => $nestedParent]);
            $db->insert($this->resources->getTableName('customer_entity'), ['store_id' => $store]);
            $insertConfigurable([], [], ['customer_id' => (int)$db->lastInsertId()]);
            $assert($history(90)['rows'] === [],
                'Out-of-scope standalone and configurable lines, bundles and nonpositive quantities are excluded.');
            $insert();
            $insert([], ['product_type' => 'virtual', 'qty_ordered' => '7.5000', 'qty_canceled' => '1.5000']);
            $insert([
                'customer_id' => $departing, 'created_at' => gmdate('Y-m-d H:i:s', $now - 10 * 86400),
            ], ['qty_ordered' => '3.2500']);
            $recent = $history(7);
            $assert($recent['rows'] === $expected['rows'] && $recent['summary'] === $expected['summary'],
                'History subtracts cancellations and groups identical quantities, ignoring the historical amount.');
            $month = $history(30);
            $assert($month['summary']['customers'] === 2 && $month['summary']['units'] === '15.2500'
                && $month['rows'][1]['after_source'] === 'native' && !$month['truncated'],
                'Window selection includes a departing member and preserves fractional quantities.');

            $earlier = ['created_at' => gmdate('Y-m-d H:i:s', $now - 7200)];
            $insertConfigurable(['qty_ordered' => '8.5000', 'qty_canceled' => '2.5000'], ['qty_ordered' => '1'], $earlier);
            $insertConfigurable(['qty_ordered' => '7.5000', 'qty_canceled' => '0.5000'], [
                'product_type' => 'virtual', 'qty_ordered' => '20', 'qty_canceled' => '1.5000',
            ], $earlier);
            $insertConfigurable(['qty_ordered' => '9.2500', 'qty_canceled' => '3.0000'], [
                'qty_ordered' => '9.2500', 'qty_canceled' => '3.0000',
            ], $earlier);
            $combined = $history(7);
            $expectedVariants = $sample("$buyer,$sku,6,4\n$buyer,$sku,6.25,1");
            $assert($combined['rows'] === $expectedVariants['rows'] && $combined['summary'] === $expectedVariants['summary'],
                'Each selected variant uses its own SKU and the parent quantity with shared cancellations counted once.');

            for ($index = 0; $index < 97; ++$index) {
                $insert();
            }
            $insertConfigurable(['qty_ordered' => '8']);
            $bounded = $history(30);
            $assert($bounded['truncated'] && count($bounded['rows']) === 2 && $bounded['rows'][0]['qty'] === '8.0000'
                && $bounded['summary']['occurrences'] === 100 && $bounded['summary']['units'] === '602.0000',
                'The newest 100 matching standalone or configurable purchases are counted before grouping.');
        } finally {
            $db->rollBack();
        }
        $assert($db->getTransactionLevel() === 0 && $history(90)['rows'] === [],
            'All temporary order records were rolled back.');
    }
}
