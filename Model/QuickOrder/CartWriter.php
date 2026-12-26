<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\QuickOrder;

use KramKit\CustomerSpecificPricing\Model\Pricing\QuoteTarget;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Checkout\Model\Cart;
use Magento\Checkout\Model\Session as Checkout;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Api\CartRepositoryInterfaceFactory;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteFactory;

/** Serialize changes to a buyer's cart and persist every reviewed line in one database transaction. */
class CartWriter
{
    public function __construct(
        private readonly ResourceConnection $resources,
        private readonly Checkout $checkout,
        private readonly Cart $cart,
        private readonly CartRepositoryInterfaceFactory $repositories,
        private readonly QuoteFactory $quotes,
        private readonly QuoteTarget $quoteTarget,
        private readonly ProductRepositoryInterface $products
    ) {
    }

    public function commit(int $customerId, int $quoteId, callable $verify): void
    {
        $db = $this->resources->getConnection();
        $original = null;
        $db->beginTransaction();
        try {
            // A buyer may have no saved cart yet. Lock the customer before looking up the current quote.
            $customer = $db->select()->from($this->resources->getTableName('customer_entity'), 'entity_id')
                ->where('entity_id = ?', $customerId)->forUpdate(true);
            if (!$db->fetchOne($customer)) {
                throw new LocalizedException(__('The customer account changed.'));
            }
            if ($quoteId) {
                $active = $db->select()->from($this->resources->getTableName('quote'), 'entity_id')
                    ->where('entity_id = ?', $quoteId)->where('customer_id = ?', $customerId)
                    ->where('is_active = ?', 1)->forUpdate(true);
                if (!$db->fetchOne($active)) {
                    throw new LocalizedException(__('Your cart is no longer active.'));
                }
            }
            $current = $this->checkout->getQuote();
            if ((int)$current->getId() !== $quoteId || (int)$current->getCustomerId() !== $customerId) {
                throw new LocalizedException(__('Your cart changed.'));
            }
            // A plugin may have read the session quote before the lock. Work on a separate fresh copy.
            if ($quoteId) {
                $quote = $this->repositories->create()->getActive($quoteId);
                if ((int)$quote->getCustomerId() !== $customerId || $quote->getCustomerIsGuest()) {
                    throw new LocalizedException(__('Your cart changed.'));
                }
            } else {
                $active = $db->select()->from($this->resources->getTableName('quote'), 'entity_id')
                    ->where('customer_id = ?', $customerId)->where('is_active = ?', 1)
                    ->where('store_id IN (?)', $current->getSharedStoreIds())->limit(1)->forUpdate(true);
                if ($db->fetchOne($active) || $current->getAllItems()) {
                    throw new LocalizedException(__('Review your current cart before adding items.'));
                }
                $quote = $this->quotes->create()->setIsActive(true);
            }
            $quote->setStore($current->getStore())->setCustomer($current->getCustomer())->setCustomerIsGuest(false);
            $targets = $verify($quote);
            if (!$targets) {
                throw new LocalizedException(__('Review the items in your quick order.'));
            }
            $original = $current;
            $this->cart->setQuote($quote);
            foreach ($targets as $id => $target) {
                $request = ['qty' => (float)$target['qty']];
                $product = (int)$id;
                if (isset($target['parent_id'])) {
                    // Magento attaches the child's options to this object. Never share it across sibling selections.
                    $product = $this->products->getById($target['parent_id'], false, (int)$quote->getStoreId(), true);
                    $request['super_attribute'] = $target['super_attribute'];
                }
                $this->cart->addProduct($product, $request);
            }
            // Magento may already have collected an empty cart during login or a currency switch.
            foreach ($quote->getAllAddresses() as $address) {
                $address->unsetData('cached_items_all');
            }
            $quote->getShippingAddress()->setCollectShippingRates(true);
            $quote->setTotalsCollectedFlag(false)->collectTotals();
            $this->validate($quote, $targets);
            $this->cart->save();
            $this->validate($quote, $targets);
            $db->commit();
        } catch (\Throwable $exception) {
            $db->rollBack();
            // Cart::save can set a new quote ID before a late observer rejects the change.
            if ($original) {
                $this->checkout->replaceQuote($original);
                $this->cart->setQuote($original);
            }
            throw $exception;
        }
        $this->checkout->replaceQuote($quote);
    }

    private function validate(Quote $quote, array $targets): void
    {
        $found = [];
        $parents = array_flip(array_column($targets, 'parent_id'));
        foreach ($quote->getAllVisibleItems() as $item) {
            $visibleId = (int)$item->getProductId();
            $id = isset($parents[$visibleId]) ? (int)$this->quoteTarget->product($item)?->getId() : $visibleId;
            if (!isset($targets[$id])) {
                // A second, malformed selection must not hide behind a valid line for the same child.
                if (isset($parents[$visibleId]) && !$id) {
                    $raw = [(int)$item->getOptionByCode('simple_product')?->getValue()];
                    foreach ($item->getChildren() ?? [] as $child) {
                        $raw[] = (int)$child->getProductId();
                    }
                    if (array_intersect_key($targets, array_flip($raw))) {
                        throw new LocalizedException(__('Unable to add every reviewed item to your cart.'));
                    }
                }
                continue;
            }
            $target = $targets[$id];
            // Tax collectors may overwrite price. The original base calculation is the catalog input amount.
            $amount = $item->getBaseTaxCalculationPrice() ?? $item->getBaseCalculationPriceOriginal();
            if (($target['parent_id'] ?? $id) !== $visibleId || isset($found[$id]) || $item->getHasError() || $item->hasCustomPrice() || $item->hasOriginalCustomPrice()
                || (int)$item->getData('kramkit_price_id') !== $target['agreement_id']
                || number_format((float)$amount, 4, '.', '') !== $target['price']
                || bccomp((string)$item->getQty(), $target['quantity'], 4) !== 0
            ) {
                throw new LocalizedException(__('An item no longer matches your quick order review.'));
            }
            $found[$id] = true;
        }
        if ($quote->getHasError() || count($found) !== count($targets)) {
            throw new LocalizedException(__('Unable to add every reviewed item to your cart.'));
        }
    }
}
