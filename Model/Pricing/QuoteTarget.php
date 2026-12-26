<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Pricing;

use Magento\Catalog\Model\Product;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Quote\Model\Quote\Item;

/** Price the visible line, using the exact product Magento selected for this buy request. */
class QuoteTarget
{
    public function __construct(private readonly Eligibility $eligibility)
    {
    }

    public function product(Item $item): ?Product
    {
        if ($item->getParentItem() || $item->hasCustomPrice() || $item->hasOriginalCustomPrice()
            || $item->isDeleted() || (float)$item->getQty() <= 0
        ) {
            return null;
        }
        $product = $item->getProduct();
        if (!$product) {
            return null;
        }
        if ($product->getTypeId() !== Configurable::TYPE_CODE) {
            return $this->eligibility->supports($product) ? $product : null;
        }
        if ($product->getCustomOption('option_ids') || $item->isChildrenCalculated()) {
            return null;
        }
        $children = $item->getChildren() ?? [];
        $selection = $item->getOptionByCode('simple_product');
        if (count($children) !== 1 || !$selection) {
            return null;
        }
        $child = reset($children);
        if (!$child instanceof Item || $child->isDeleted() || $child->hasCustomPrice()
            || $child->hasOriginalCustomPrice() || (int)$selection->getValue() !== (int)$child->getProductId()
        ) {
            return null;
        }
        $variant = $child->getProduct();
        return $variant && $this->eligibility->supports($variant) ? $variant : null;
    }
}
