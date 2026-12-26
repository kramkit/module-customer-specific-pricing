<?php
declare(strict_types=1);

use KramKit\CustomerSpecificPricing\Controller\Price\View;
use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use KramKit\CustomerSpecificPricing\Model\Config;
use KramKit\CustomerSpecificPricing\Model\Pricing\Simulator;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\Response\Http;
use Magento\Framework\App\State;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\DataObject;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || !in_array($argc, [6, 7], true) || !getenv('PRICING_TEST_DB')
    || !ctype_digit($argv[2]) || (int)$argv[2] < 1 || !ctype_digit($argv[3]) || (int)$argv[3] < 1
) {
    throw new RuntimeException('Set PRICING_TEST_DB and supply an independent disposable Magento root, store view ID, buyer ID, parent SKU, hidden child SKU and optional unlinked parent SKU.');
}
// Keep login/session headers writable until every check has finished.
ob_start();
require rtrim($argv[1], '/') . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('frontend');
$om->configure($om->get(ConfigLoaderInterface::class)->load('frontend'));
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
if ($db->fetchOne('SELECT DATABASE()') !== getenv('PRICING_TEST_DB') || $db->getTransactionLevel() !== 0) {
    throw new RuntimeException('Use the intended independent disposable database with no existing transaction.');
}
$storeId = (int)$argv[2];
$customerId = (int)$argv[3];
$stores = $om->get(StoreManagerInterface::class);
$stores->setCurrentStore($storeId);
$store = $stores->getStore();
$customer = $om->get(CustomerRepositoryInterface::class)->getById($customerId);
$products = $om->get(ProductRepositoryInterface::class);
$parent = clone $products->get($argv[4], false, $storeId, true);
$child = clone $products->get($argv[5], false, $storeId, true);
$manager = $om->get(AgreementManager::class);
$simulator = $om->get(Simulator::class);
$scope = ['website_id' => (int)$store->getWebsiteId(), 'customer_id' => $customerId, 'sku' => $argv[5]];
$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo 'PASS  ' . $message . PHP_EOL;
};
$check($om->get(Config::class)->isEnabled($storeId) && !$manager->search($scope, 1),
    'Pricing is enabled and the customer/variant pair has no previous agreements');
$check($parent->getSku() === $argv[4] && $child->getSku() === $argv[5]
    && $parent->getTypeId() === Configurable::TYPE_CODE
    && (int)$parent->getStatus() === Status::STATUS_ENABLED && $parent->isVisibleInSiteVisibility()
    && (int)$child->getStatus() === Status::STATUS_ENABLED
    && (int)$child->getVisibility() === Visibility::VISIBILITY_NOT_VISIBLE
    && (int)$parent->getTaxClassId() === 0 && (int)$child->getTaxClassId() === 0
    && in_array((int)$store->getWebsiteId(), array_map('intval', $parent->getWebsiteIds()), true)
    && $parent->isSaleable() && $child->isSaleable(),
    'Enabled, saleable configurable and hidden child use no tax');
$type = $parent->getTypeInstance();
$linkedIds = array_map('intval', $type->getUsedProductIds($parent));
$check(in_array((int)$child->getId(), $linkedIds, true), 'The hidden child belongs to the parent');
$selection = [];
foreach ($type->getConfigurableAttributes($parent) as $attribute) {
    $productAttribute = $attribute->getProductAttribute();
    $value = $child->getData($productAttribute->getAttributeCode());
    $check($value !== null && $value !== '', 'The child supplies configurable attribute ' . $productAttribute->getAttributeCode());
    $selection[(int)$productAttribute->getId()] = $value;
}
$check((bool)$selection, 'A real configurable buy request can be built');
$wrongParent = null;
if ($argc === 7) {
    $wrongParent = $products->get($argv[6], false, $storeId, true);
    $check($wrongParent->getSku() === $argv[6] && $wrongParent->getTypeId() === Configurable::TYPE_CODE
        && (int)$wrongParent->getId() !== (int)$parent->getId()
        && !in_array((int)$child->getId(), array_map('intval', $wrongParent->getTypeInstance()->getUsedProductIds($wrongParent)), true),
        'The optional configurable parent is unrelated to this child');
}
$session = $om->get(Session::class);
$quoteId = null;
$db->beginTransaction();
try {
    $base = $simulator->run($storeId, $customerId, $argv[5], '6');
    $check($base['native'] >= 10 && $base['native'] === $base['regular'], 'The child has regular native pricing of at least 10');
    $fixed = number_format($base['regular'] * 0.8, 2, '.', '');
    $input = $scope + ['currency_code' => $store->getBaseCurrencyCode(), 'reference' => 'Variant pilot'];
    $low = $manager->create($input + ['min_qty' => '1', 'price_type' => 'fixed', 'price_value' => $fixed], 0);
    $tier = $manager->create($input + ['min_qty' => '5', 'price_type' => 'percent', 'price_value' => '30'], 0);
    $result = $simulator->run($storeId, $customerId, $argv[5], '6');
    $check($result['agreement_id'] === $tier, 'Simulation selects the child percentage break at quantity six');
    $session->setCustomerDataAsLoggedIn($customer);
    $request = $om->get(RequestInterface::class);
    $request->setMethod('POST')->setParams([
        'product' => (string)$parent->getId(), 'variant' => (string)$child->getId(), 'qty' => '6',
        'customer_id' => '0', 'form_key' => $om->get(FormKey::class)->getFormKey(),
    ]);
    $fetch = static function () use ($om): ?string {
        $response = $om->create(Http::class);
        $om->create(View::class)->execute()->renderResult($response);
        $header = $response->getHeader('Cache-Control');
        if (!$header || !str_contains($header->getFieldValue(), 'private') || !str_contains($header->getFieldValue(), 'no-store')) {
            throw new RuntimeException('The variant response must be private and non-cacheable.');
        }
        return json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR)['message'];
    };
    $check((bool)$fetch(), 'The buyer receives a private parent/variant price note at quantity six');
    $request->setParam('variant', null);
    $request->setParams(['product' => (string)$child->getId(), 'qty' => '6', 'form_key' => $om->get(FormKey::class)->getFormKey()]);
    $check($fetch() === null, 'A direct hidden-child request cannot disclose its price');
    $request->setParam('variant', (string)$child->getId());
    $check($fetch() === null, 'A child cannot act as its own configurable parent');
    if ($wrongParent) {
        $request->setParam('product', (string)$wrongParent->getId());
        $check($fetch() === null, 'An unrelated configurable parent cannot disclose the child price');
    } else {
        echo 'SKIP  Unrelated configurable parent check: no optional parent SKU supplied' . PHP_EOL;
    }
    $quote = $om->create(Quote::class);
    $quote->setStore($store)->setIsActive(true)->setIsMultiShipping(false);
    $quote->assignCustomer($customer)->setCustomerIsGuest(false);
    $item = $quote->addProduct($parent, new DataObject(['qty' => 6, 'super_attribute' => $selection]));
    $check($item instanceof Quote\Item && !$item->getParentItem() && !$item->getHasError() && !$quote->getHasError(),
        'Magento accepts six saleable units through the configurable buy request');
    $visible = $quote->getAllVisibleItems();
    $children = $item->getChildren() ?? [];
    $check(count($visible) === 1 && reset($visible) === $item && count($children) === 1
        && (int)reset($children)->getProductId() === (int)$child->getId(), 'The visible parent contains exactly the selected child');
    $collect = static function () use (&$quote): float {
        $quote->setTotalsCollectedFlag(false)->collectTotals();
        return (float)$quote->getBaseSubtotal();
    };
    $assertPrice = static function (float $unit, int $qty, ?int $agreement, string $message) use (&$item, $collect, $check): void {
        $expected = round(round($unit, 2) * $qty, 2);
        $check(abs($collect() - $expected) < 0.0001 && abs($collect() - $expected) < 0.0001
            && abs((float)$item->getBaseRowTotal() - $expected) < 0.0001
            && (int)$item->getData('kramkit_price_id') === (int)$agreement
            && !$item->hasCustomPrice() && !$item->hasOriginalCustomPrice(), $message);
    };
    $assertPrice((float)$result['price'], 6, $tier, 'Repeated collections price and mark the visible parent from the child agreement');
    $item->setQty(2);
    $assertPrice((float)$fixed, 2, $low, 'Changing parent quantity selects the fixed child agreement');
    $item->setQty(6);
    $assertPrice((float)$result['price'], 6, $tier, 'Restoring parent quantity restores the percentage agreement');
    // Persist only when quote and item resources participate in our rollback connection.
    $quoteResource = $om->get(\Magento\Quote\Model\ResourceModel\Quote::class);
    $itemResource = $om->get(\Magento\Quote\Model\ResourceModel\Quote\Item::class);
    if ($quoteResource->getConnection() === $db && $itemResource->getConnection() === $db && $db->getTransactionLevel() === 1) {
        $quote->save();
        $quoteId = (int)$quote->getId();
        $check($quoteId > 0 && $db->getTransactionLevel() === 1, 'Quote save remains inside the rollback transaction');
        $quote = $om->create(Quote::class)->setStore($store)->load($quoteId);
        $visible = $quote->getAllVisibleItems();
        $check(count($visible) === 1, 'Reload preserves one visible parent');
        $item = reset($visible);
        $assertPrice((float)$result['price'], 6, $tier, 'Reloaded quote recalculates the selected child agreement');
    } else {
        echo 'SKIP  Quote reload: resources do not share the rollback connection' . PHP_EOL;
    }
    $manager->revoke($tier, 0);
    $assertPrice((float)$fixed, 6, $low, 'Revoking the percentage break restores the fixed child agreement');
    $manager->revoke($low, 0);
    $assertPrice((float)$base['native'], 6, null, 'Revoking all agreements restores native parent totals and clears the marker');
} finally {
    try {
        $session->clearStorage();
    } finally {
        $db->rollBack();
    }
}
$check(!$manager->search($scope, 1), 'Temporary child agreements were rolled back');
if ($quoteId !== null) {
    $check(!$db->fetchOne($db->select()->from($resource->getTableName('quote'), ['entity_id'])->where('entity_id = ?', $quoteId)),
        'The temporary quote was rolled back');
}
ob_end_flush();
