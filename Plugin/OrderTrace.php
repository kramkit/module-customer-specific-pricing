<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Plugin;

use Magento\Quote\Model\Quote\Item;
use Magento\Quote\Model\Quote\Item\ToOrderItem;
use Magento\Sales\Model\Order\Item as OrderItem;

class OrderTrace
{
    public function afterConvert(ToOrderItem $subject, OrderItem $orderItem, $item): OrderItem
    {
        if ($item instanceof Item && $item->getData('kramkit_price_id')) {
            $orderItem->setData('kramkit_price_id', (int)$item->getData('kramkit_price_id'));
        }
        return $orderItem;
    }
}
