<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Pricing;

use KramKit\CatalogPermissions\Api\BuyerContextInterface;
use Magento\Framework\Module\Manager;
use Magento\Framework\ObjectManager\TMapFactory;

/** Resolve the optional permissions contract only when its provider is enabled. */
class Visibility
{
    private ?BuyerContextInterface $buyerContext = null;

    public function __construct(private readonly Manager $modules, private readonly TMapFactory $mapFactory)
    {
    }

    public function allows(int $storeId, int $customerId, int $productId): bool
    {
        if (!$this->modules->isEnabled('KramKit_CatalogPermissions')) {
            return true;
        }
        if (!interface_exists(BuyerContextInterface::class)) {
            return false;
        }
        // Reuse Magento’s shared service, always resolve the current policy for each product.
        $this->buyerContext ??= $this->mapFactory->createSharedObjectsMap([
            'type' => BuyerContextInterface::class,
            'array' => ['buyer' => BuyerContextInterface::class],
        ])['buyer'];
        $policy = $this->buyerContext->forProduct($productId);
        return $policy['store_id'] === $storeId && $policy['customer_id'] === $customerId
            && $policy['price_visible'] && $policy['can_buy'];
    }
}
