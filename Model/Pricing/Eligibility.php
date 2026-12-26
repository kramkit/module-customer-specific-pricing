<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Pricing;

use Magento\Catalog\Model\Product;

class Eligibility
{
    public function supports(Product $product): bool
    {
        return in_array($product->getTypeId(), ['simple', 'virtual'], true)
            && !$product->getHasOptions()
            && !$product->getRequiredOptions()
            && !$product->getCustomOption('option_ids');
    }
}
