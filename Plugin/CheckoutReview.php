<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Plugin;

use KramKit\CustomerSpecificPricing\Model\Config;
use KramKit\CustomerSpecificPricing\Model\Pricing\AgreementLookup;
use KramKit\CustomerSpecificPricing\Model\Pricing\QuoteTarget;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteManagement;

/** An agreement may have changed while a shopper was entering payment details. */
class CheckoutReview
{
    public function __construct(
        private readonly Config $config,
        private readonly AgreementLookup $agreements,
        private readonly QuoteTarget $target
    ) {
    }

    public function beforeSubmit(QuoteManagement $subject, Quote $quote, array $orderData = []): void
    {
        $items = $quote->getAllVisibleItems();
        if (!$items || $quote->getIsMultiShipping()) {
            return;
        }
        $hasContract = false;
        $canApply = $quote->getCustomerId() && !$quote->getCustomerIsGuest()
            && $this->config->isEnabled((int)$quote->getStoreId());
        $ids = [];
        foreach ($items as $item) {
            $hasContract = $hasContract || (bool)$item->getData('kramkit_price_id');
            if (!$hasContract && $canApply && ($target = $this->target->product($item))) {
                $ids[] = (int)$target->getId();
            }
        }
        if (!$hasContract && (!$ids || !$this->agreements->hasActive($quote->getStore(), (int)$quote->getCustomerId(), $ids))) {
            return;
        }
        $before = $this->amounts($quote);
        $quote->setTotalsCollectedFlag(false)->collectTotals();
        if ($before !== $this->amounts($quote)) {
            throw new LocalizedException(
                __('Your prices have changed. Return to the cart and review the new totals before placing the order.')
            );
        }
    }

    private function amounts(Quote $quote): array
    {
        $amounts = [round((float)$quote->getGrandTotal(), 4), round((float)$quote->getBaseGrandTotal(), 4)];
        foreach ($quote->getAllVisibleItems() as $item) {
            $amounts[] = [(int)$item->getProductId(), round((float)$item->getBaseRowTotal(), 4)];
        }
        return $amounts;
    }
}
