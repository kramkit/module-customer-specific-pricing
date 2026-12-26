<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Plugin;

use KramKit\CustomerSpecificPricing\Model\Config;
use KramKit\CustomerSpecificPricing\Model\Pricing\AgreementLookup;
use KramKit\CustomerSpecificPricing\Model\Pricing\Calculator;
use KramKit\CustomerSpecificPricing\Model\Pricing\QuoteTarget;
use Magento\Quote\Api\Data\ShippingAssignmentInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address\Total;
use Magento\Quote\Model\Quote\Address\Total\Subtotal;
use Magento\Quote\Model\Quote\Item;

class QuotePricing
{
    /** @var array<int,array> Eligible breaks keyed by quote item object, only inside subtotal collection. */
    private array $pending = [];

    public function __construct(
        private readonly Config $config,
        private readonly AgreementLookup $agreements,
        private readonly Calculator $calculator,
        private readonly QuoteTarget $target
    ) {
    }

    public function aroundCollect(
        Subtotal $subject,
        callable $proceed,
        Quote $quote,
        ShippingAssignmentInterface $assignment,
        Total $total
    ): Subtotal {
        $previous = $this->pending;
        $this->pending = [];
        try {
            $this->prepare($quote, $assignment->getItems() ?? []);
            return $proceed($quote, $assignment, $total);
        } finally {
            $this->pending = $previous;
        }
    }

    private function prepare(Quote $quote, array $items): void
    {
        $customerId = (int)$quote->getCustomerId();
        $enabled = $customerId > 0 && !$quote->getCustomerIsGuest() && !$quote->getIsMultiShipping()
            && $this->config->isEnabled((int)$quote->getStoreId());
        $products = [];
        $maxQty = 0.0;
        foreach ($items as $item) {
            if (!$item instanceof Item) {
                continue;
            }
            if ($item->getData('kramkit_price_id')) {
                $item->setData('kramkit_price_id', null);
                $this->resetAmounts($item);
            }
            if ($enabled && ($target = $this->target->product($item))) {
                $products[spl_object_id($item)] = (int)$target->getId();
                $maxQty = max($maxQty, (float)$item->getQty());
            }
        }
        if (!$products) {
            return;
        }
        $store = $quote->getStore();
        $breaks = $this->agreements->active($store, $customerId, array_values($products), maxQty: $maxQty);
        $rate = $breaks ? (float)$store->getCurrentCurrencyRate() : null;
        foreach ($products as $objectId => $productId) {
            $this->pending[$objectId] = [$productId, $breaks[$productId] ?? [], $rate, $maxQty, $customerId];
        }
    }

    /** Magento has just set the native final price, including tier, special and catalog rules. */
    public function beforeCalcRowTotal(Item $subject): void
    {
        if (!$this->pending) {
            return;
        }
        $key = spl_object_id($subject);
        if (!isset($this->pending[$key])) {
            return;
        }
        [$productId, $breaks, $rate, $maxQty, $buyer] = $this->pending[$key];
        unset($this->pending[$key]);
        $qty = (float)$subject->getQty();
        // A third-party collector can increase a quantity after the batch was read.
        if ($qty > $maxQty) {
            $store = $subject->getStore();
            $breaks = $this->agreements->active($store, $buyer, [$productId], maxQty: $qty)[$productId] ?? [];
            $rate = (float)$store->getCurrentCurrencyRate();
        }
        if (!$breaks) {
            return;
        }
        $product = $this->target->product($subject);
        if (!$product || (int)$product->getId() !== $productId) {
            return;
        }
        $decision = $this->calculator->winner(
            (float)$product->getPrice(),
            (float)$subject->getPrice(),
            $qty,
            $breaks,
            $rate
        );
        if ($decision->agreementId !== null) {
            $this->resetAmounts($subject);
            $subject->setPrice($decision->price);
            $subject->setData('kramkit_price_id', $decision->agreementId);
        }
    }

    private function resetAmounts(Item $item): void
    {
        foreach (['calculation_price', 'base_calculation_price', 'converted_price',
            'tax_calculation_price', 'base_tax_calculation_price'] as $key) {
            $item->unsetData($key);
        }
    }
}
