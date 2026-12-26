<?php
declare(strict_types=1);

/**
 * Disposable database only. Set PRICING_TEST_DB and pass Magento root, store ID, buyer ID, exact SKU,
 * expected unit price, agreement ID, and optionally flatrate_flatrate (default) or freeshipping_freeshipping.
 * Use a .test buyer with no active cart and a salable simple product with a winning agreement for quantity two.
 * Use the same base and display currency, no taxes or discounts, disabled sales order email and enabled Check / Money Order.
 */

use KramKit\CustomerSpecificPricing\Model\Config;
use KramKit\CustomerSpecificPricing\Model\Pricing\Eligibility;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\PaymentInterfaceFactory;
use Magento\Sales\Api\InvoiceOrderInterface;
use Magento\Sales\Api\RefundOrderInterface;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\Invoice;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$database = getenv('PRICING_TEST_DB');
$shippingMethod = $argv[7] ?? 'flatrate_flatrate';
if (($argc !== 7 && $argc !== 8) || !$database || $argv[4] === ''
    || !preg_match('/^\d{1,8}(?:\.\d{1,4})?$/D', $argv[5]) || round((float)$argv[5], 2) <= 0
    || !in_array($shippingMethod, ['flatrate_flatrate', 'freeshipping_freeshipping'], true)
) {
    fwrite(STDERR, "Set PRICING_TEST_DB and supply Magento root, store ID, buyer ID, exact SKU, expected unit price, agreement ID and optional offline shipping method.\n");
    exit(1);
}
foreach ([$argv[2], $argv[3], $argv[6]] as $id) {
    if (!ctype_digit($id) || (int)$id < 1) {
        fwrite(STDERR, "Store, buyer and agreement IDs must be positive integers.\n");
        exit(1);
    }
}

$storeId = (int)$argv[2];
$buyerId = (int)$argv[3];
$sku = $argv[4];
$unitPrice = (float)$argv[5];
$agreementId = (int)$argv[6];
$qty = 2;
$subtotal = round($unitPrice, 2) * $qty;
$sameAmount = static fn (mixed $actual, float $expected): bool =>
    is_numeric($actual) && abs((float)$actual - $expected) < 0.00005;
$check = static function (bool $result, string $message): void {
    if (!$result) {
        fwrite(STDERR, "FAIL  $message\n");
        throw new RuntimeException('Order lifecycle assertion failed.');
    }
    fwrite(STDOUT, "PASS  $message\n");
};

ini_set('display_errors', '0');
ob_start();
$stage = 'Magento bootstrap';
$status = 0;
try {
    require rtrim($argv[1], '/') . '/app/bootstrap.php';
    $om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
    $om->get(State::class)->setAreaCode('frontend');
    $om->configure($om->get(ConfigLoaderInterface::class)->load('frontend'));
    $resources = $om->get(ResourceConnection::class);
    $db = $resources->getConnection();

    $stage = 'disposable database safety checks';
    $check($db->fetchOne('SELECT DATABASE()') === $database && $db->getTransactionLevel() === 0
        && $db === $resources->getConnection('checkout') && $db === $resources->getConnection('sales'),
        'The disposable database is confirmed and checkout and sales share its rollback boundary.');

    $stage = 'fixture validation';
    $read = static fn (string $table, string $column, int $id): array => $db->fetchAll(
        $db->select()->from($resources->getTableName($table))->where($column . ' = ?', $id)
    );
    $stores = $om->get(StoreManagerInterface::class);
    $stores->setCurrentStore($storeId);
    $store = $stores->getStore();
    $scope = $om->get(ScopeConfigInterface::class);
    $check($om->get(Config::class)->isEnabled($storeId)
        && $store->getBaseCurrencyCode() === $store->getCurrentCurrencyCode()
        && !$scope->isSetFlag('sales_email/order/enabled', ScopeInterface::SCOPE_STORE, $storeId),
        'Customer pricing is enabled, the currencies match and order email is disabled.');
    $buyer = $om->get(CustomerRepositoryInterface::class)->getById($buyerId);
    $check(str_ends_with(strtolower((string)$buyer->getEmail()), '.test'),
        'The buyer uses a reserved .test email domain.');
    $product = $om->get(ProductRepositoryInterface::class)->get($sku, false, $storeId);
    $check($product->getSku() === $sku && $product->getTypeId() === 'simple'
        && $om->get(Eligibility::class)->supports($product) && $product->isSalable(),
        'The supplied SKU matches a salable simple product without customizable options.');

    $quoteId = $orderId = $invoiceId = $creditmemoId = 0;
    $db->beginTransaction();
    try {
        $stage = 'customer cart setup';
        $activeCart = $db->select()->from($resources->getTableName('quote'), 'entity_id')
            ->where('customer_id = ?', $buyerId)->where('is_active = 1')->limit(1);
        $check(!$db->fetchOne($activeCart), 'The test buyer has no active cart.');
        $om->get(CustomerSession::class)->setCustomerDataAsLoggedIn($buyer);
        $carts = $om->get(CartManagementInterface::class);
        $quotes = $om->get(CartRepositoryInterface::class);
        $quoteId = (int)$carts->createEmptyCartForCustomer($buyerId);
        $quote = $quotes->getActive($quoteId);
        $address = [
            'firstname' => 'Integration',
            'lastname' => 'Buyer',
            'street' => ['100 Test Street'],
            'city' => 'Los Angeles',
            'country_id' => 'US',
            'region_id' => $om->get(\Magento\Directory\Model\RegionFactory::class)
                ->create()->loadByCode('CA', 'US')->getId(),
            'postcode' => '90012',
            'telephone' => '2135550100',
            'email' => $buyer->getEmail(),
            'save_in_address_book' => 0,
        ];
        $quote->getBillingAddress()->addData($address);
        $quote->getShippingAddress()->addData($address)
            ->setLimitCarrier(explode('_', $shippingMethod, 2)[0])
            ->setShippingMethod($shippingMethod)
            ->setCollectShippingRates(true);
        $item = $quote->addProduct($product, $qty);
        $check($item instanceof \Magento\Quote\Model\Quote\Item, 'The simple product was added at quantity two.');
        $quote->setTotalsCollectedFlag(false)->collectTotals();
        $baseGrandTotal = $subtotal + (float)$quote->getShippingAddress()->getBaseShippingAmount();
        $check($quote->getShippingAddress()->getShippingMethod() === $shippingMethod
            && $sameAmount($quote->getBaseSubtotal(), $subtotal)
            && $sameAmount($quote->getBaseGrandTotal(), $baseGrandTotal)
            && (int)$item->getData('kramkit_price_id') === $agreementId,
            'The signed-in quote uses the expected agreement and offline shipping method.');
        $quotes->save($quote);

        $stage = 'order placement';
        $payment = $om->get(PaymentInterfaceFactory::class)->create()->setMethod('checkmo');
        $orderId = (int)$carts->placeOrder($quoteId, $payment);
        $orderRows = $read('sales_order', 'entity_id', $orderId);
        $orderItems = $read('sales_order_item', 'order_id', $orderId);
        $order = $orderRows[0] ?? [];
        $line = $orderItems[0] ?? [];
        $check(count($orderRows) === 1 && count($orderItems) === 1
            && (int)$order['quote_id'] === $quoteId && (int)$order['customer_id'] === $buyerId
            && !(bool)$order['customer_is_guest'] && $order['shipping_method'] === $shippingMethod
            && $sameAmount($order['base_subtotal'], $subtotal)
            && $sameAmount($order['base_grand_total'], $baseGrandTotal)
            && $sameAmount($order['grand_total'], $baseGrandTotal)
            && $sameAmount($order['base_tax_amount'], 0.0) && $sameAmount($order['base_discount_amount'], 0.0)
            && $line['sku'] === $sku && $sameAmount($line['qty_ordered'], (float)$qty)
            && $sameAmount($line['price'], $unitPrice) && $sameAmount($line['base_price'], $unitPrice)
            && $sameAmount($line['row_total'], $subtotal) && $sameAmount($line['base_row_total'], $subtotal)
            && (int)$line['kramkit_price_id'] === $agreementId,
            'The saved order and line retain the buyer, quantity, negotiated amounts and agreement ID.');
        $paymentRows = $read('sales_order_payment', 'parent_id', $orderId);
        $check(count($paymentRows) === 1 && $paymentRows[0]['method'] === 'checkmo',
            'Magento saved the offline payment method.');

        $stage = 'offline invoice';
        $invoiceId = (int)$om->get(InvoiceOrderInterface::class)->execute($orderId, false, [], false);
        $invoice = $read('sales_invoice', 'entity_id', $invoiceId)[0] ?? [];
        $invoiceItems = $read('sales_invoice_item', 'parent_id', $invoiceId);
        $invoiceLine = $invoiceItems[0] ?? [];
        $check($invoice && count($invoiceItems) === 1
            && (int)$invoice['order_id'] === $orderId && (int)$invoice['state'] === Invoice::STATE_PAID
            && $sameAmount($invoice['base_grand_total'], $baseGrandTotal)
            && (int)$invoiceLine['order_item_id'] === (int)$line['item_id']
            && $sameAmount($invoiceLine['qty'], (float)$qty)
            && $sameAmount($invoiceLine['base_price'], $unitPrice)
            && $sameAmount($invoiceLine['base_row_total'], $subtotal),
            'The paid offline invoice covers the complete negotiated order.');

        $stage = 'full offline credit memo';
        $creditmemoId = (int)$om->get(RefundOrderInterface::class)->execute($orderId, [], false, false);
        $creditmemo = $read('sales_creditmemo', 'entity_id', $creditmemoId)[0] ?? [];
        $creditmemoItems = $read('sales_creditmemo_item', 'parent_id', $creditmemoId);
        $refundLine = $creditmemoItems[0] ?? [];
        $refundedOrder = $read('sales_order', 'entity_id', $orderId)[0];
        $check($creditmemo && count($creditmemoItems) === 1
            && (int)$creditmemo['order_id'] === $orderId && empty($creditmemo['invoice_id'])
            && (int)$creditmemo['state'] === Creditmemo::STATE_REFUNDED
            && $sameAmount($creditmemo['base_grand_total'], $baseGrandTotal)
            && $sameAmount($creditmemo['grand_total'], $baseGrandTotal)
            && $sameAmount($refundedOrder['base_total_refunded'], $baseGrandTotal)
            && $sameAmount($refundedOrder['base_total_offline_refunded'], $baseGrandTotal)
            && (int)$refundLine['order_item_id'] === (int)$line['item_id']
            && $sameAmount($refundLine['qty'], (float)$qty)
            && $sameAmount($refundLine['base_price'], $unitPrice)
            && $sameAmount($refundLine['base_row_total'], $subtotal),
            'The saved credit memo refunds the full paid amount offline, including shipping.');
    } finally {
        try {
            $om->get(CustomerSession::class)->clearStorage();
            $om->get(CheckoutSession::class)->clearStorage();
        } finally {
            $db->rollBack();
        }
    }

    $stage = 'rollback verification';
    $check($db->getTransactionLevel() === 0
        && !$read('quote', 'entity_id', $quoteId) && !$read('sales_order', 'entity_id', $orderId)
        && !$read('sales_invoice', 'entity_id', $invoiceId) && !$read('sales_creditmemo', 'entity_id', $creditmemoId),
        'Rollback removed the test quote, order, invoice and credit memo.');
} catch (Throwable $failure) {
    fwrite(STDERR, 'Order lifecycle stopped at ' . $stage . ' (' . get_class($failure) . ").\n");
    $status = 1;
} finally {
    ob_end_clean();
}
exit($status);
