<?php
declare(strict_types=1);

use KramKit\CustomerSpecificPricing\Controller\Price\Listing;
use KramKit\CustomerSpecificPricing\Controller\Price\View;
use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use KramKit\CustomerSpecificPricing\Model\Config;
use KramKit\CustomerSpecificPricing\Model\Pricing\Simulator;
use KramKit\CustomerSpecificPricing\Plugin\CheckoutReview;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\Response\Http;
use Magento\Framework\App\State;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item\ToOrderItem;
use Magento\Quote\Model\QuoteManagement;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || $argc !== 5 || !getenv('PRICING_TEST_DB') || (int)$argv[2] < 1 || (int)$argv[3] < 1) {
    throw new RuntimeException('Set PRICING_TEST_DB and supply a disposable Magento root, store view ID, buyer ID and SKU.');
}
ob_start();
require rtrim($argv[1], '/') . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('frontend');
$om->configure($om->get(ConfigLoaderInterface::class)->load('frontend'));
$db = $om->get(ResourceConnection::class)->getConnection();
$storeId = (int)$argv[2];
$customerId = (int)$argv[3];
$sku = $argv[4];
if ($db->fetchOne('SELECT DATABASE()') !== getenv('PRICING_TEST_DB') || $db->getTransactionLevel() !== 0) {
    throw new RuntimeException('Use the intended isolated database with no existing transaction.');
}
$stores = $om->get(StoreManagerInterface::class);
$stores->setCurrentStore($storeId);
$store = $stores->getStore();
$customer = $om->get(CustomerRepositoryInterface::class)->getById($customerId);
$manager = $om->get(AgreementManager::class);
$simulator = $om->get(Simulator::class);
$scope = ['website_id' => (int)$store->getWebsiteId(), 'customer_id' => $customerId, 'sku' => $sku];
if (!$om->get(Config::class)->isEnabled($storeId) || $manager->search($scope, 1)) {
    throw new RuntimeException('Enable pricing and choose a fresh test customer and product pair.');
}
$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo 'PASS  ' . $message . PHP_EOL;
};
$session = $om->get(Session::class);
$db->beginTransaction();
try {
    $base = $simulator->run($storeId, $customerId, $sku, '6');
    $check($base['native'] >= 10 && $base['native'] === $base['regular'], 'Regular test product at standard pricing');
    $fixed = number_format($base['native'] * 0.8, 2, '.', '');
    $input = $scope + ['currency_code' => $store->getBaseCurrencyCode(), 'reference' => 'Pilot México'];
    $low = $manager->create($input + ['min_qty' => '1', 'price_type' => 'fixed', 'price_value' => $fixed], 0);
    $tier = $manager->create($input + ['min_qty' => '5', 'price_type' => 'percent', 'price_value' => '30'], 0);
    $result = $simulator->run($storeId, $customerId, $sku, '6');
    $check($result['agreement_id'] === $tier, 'Simulator selects the percentage break');
    $product = clone $om->get(ProductRepositoryInterface::class)->get($sku, false, $storeId, true);
    $quote = $om->create(Quote::class);
    $quote->setStore($store)->setIsActive(true)->setIsMultiShipping(false);
    $quote->assignCustomer($customer)->setCustomerIsGuest(false);
    $item = $quote->addProduct($product, 6);
    $check($item instanceof Quote\Item, 'Product can be added to the test cart');
    $collect = static function () use ($quote): float {
        $quote->setTotalsCollectedFlag(false)->collectTotals();
        return (float)$quote->getBaseSubtotal();
    };
    $expected = round(round($result['price'], 2) * 6, 2);
    $check($collect() === $expected && $collect() === $expected, 'Repeated cart collections agree with simulation');
    $check(!$item->hasCustomPrice() && !$item->hasOriginalCustomPrice(), 'No custom price persisted');
    $line = $om->get(ToOrderItem::class)->convert($item);
    $check((int)$line->getData('kramkit_price_id') === $tier && (float)$line->getBaseRowTotal() === $expected,
        'Order conversion preserves the price and agreement ID');
    $session->setCustomerDataAsLoggedIn($customer);
    $request = $om->get(RequestInterface::class);
    $request->setMethod('POST')->setParams([
        'product' => (string)$product->getId(),
        'qty' => '6',
        'customer_id' => '0',
        'form_key' => $om->get(FormKey::class)->getFormKey(),
    ]);
    $fetch = static function () use ($om): ?string {
        $response = $om->create(Http::class);
        $om->create(View::class)->execute()->renderResult($response);
        if (!str_contains($response->getHeader('Cache-Control')->getFieldValue(), 'no-store')) {
            throw new RuntimeException('The private response must not be cached.');
        }
        return json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR)['message'];
    };
    $display = $om->get(Config::class)->isCatalogPricesEnabled($storeId);
    $check((bool)$fetch() === $display, 'Product price follows the store display setting and current account');
    $request->setParam('products', (string)$product->getId());
    $response = $om->create(Http::class);
    $om->create(Listing::class)->execute()->renderResult($response);
    $messages = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR)['messages'];
    $check(isset($messages[$product->getId()]) === $display
        && str_contains($response->getHeader('Cache-Control')->getFieldValue(), 'no-store'),
        'Listing price follows the store display setting and prevents caching');
    $request->setParam('form_key', 'invalid');
    $check($fetch() === null, 'Invalid form key cannot read private prices');
    $session->clearStorage();
    $request->setParam('form_key', $om->get(FormKey::class)->getFormKey());
    $request->setParam('customer_id', (string)$customerId);
    $check($fetch() === null, 'Guest cannot request a customer price');
    $manager->revoke($tier, 0);
    $changed = false;
    try {
        $om->get(CheckoutReview::class)->beforeSubmit($om->get(QuoteManagement::class), $quote);
    } catch (LocalizedException $exception) {
        $changed = str_contains($exception->getRawMessage(), 'prices have changed');
    }
    $check($changed && (int)$item->getData('kramkit_price_id') === $low, 'Revoke forces review at the lower threshold');
    $check($collect() === round((float)$fixed * 6, 2), 'Fixed agreement now applies');
    $quote->setCustomerIsGuest(true);
    $check($collect() === round(round($base['native'], 2) * 6, 2) && !$item->getData('kramkit_price_id'),
        'Switching to guest restores native pricing');
} finally {
    $session->clearStorage();
    $db->rollBack();
}
$check(!$manager->search($scope, 1), 'Temporary agreements rolled back');
ob_end_flush();
