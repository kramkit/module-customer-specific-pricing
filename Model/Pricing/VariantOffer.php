<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Pricing;

use KramKit\CustomerSpecificPricing\Model\Config;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\ConfigurableProduct\Model\ResourceModel\Product\Type\Configurable as VariantLinks;
use Magento\Store\Model\Store;

/** Resolve a child offer only through its accessible configurable parent. */
class VariantOffer
{
    public function __construct(
        private readonly Config $config,
        private readonly ProductRepositoryInterface $products,
        private readonly Eligibility $eligibility,
        private readonly CatalogOffers $offers,
        private readonly AgreementLookup $lookup,
        private readonly Calculator $calculator,
        private readonly VariantLinks $links
    ) {
    }

    /** @return array{product:Product,price:float}|null Website base amount before cart rules. */
    public function forBuyer(Store $store, int $buyer, int $groupId, int $parentId, int $variantId, float $qty): ?array
    {
        if ($buyer <= 0 || $parentId <= 0 || $variantId <= 0 || $qty <= 0
            || !$this->config->isEnabled((int)$store->getId())
        ) {
            return null;
        }
        $breaks = $this->lookup->active($store, $buyer, [$variantId], maxQty: $qty)[$variantId] ?? [];
        if (!$breaks || $variantId === $parentId
            || !in_array($parentId, array_map('intval', $this->links->getParentIdsByChild($variantId)), true)
        ) {
            return null;
        }
        $storeId = (int)$store->getId();
        $parent = $this->products->getById($parentId, false, $storeId);
        if ($parent->getTypeId() !== Configurable::TYPE_CODE || $parent->getOptions()
            || !$this->onWebsite($parent, $store) || !$this->offers->canDisplay($parent, $store, $buyer)
        ) {
            return null;
        }
        $product = clone $this->products->getById($variantId, false, $storeId);
        if (!$this->eligibility->supports($product) || !$this->onWebsite($product, $store)
            || !$this->offers->canDisplay($product, $store, $buyer, false)
        ) {
            return null;
        }
        $product->setCustomerGroupId($groupId);
        $product->setFinalPrice(null);
        $decision = $this->calculator->winner(
            (float)$product->getPrice(),
            (float)$product->getFinalPrice($qty),
            $qty,
            $breaks,
            (float)$store->getCurrentCurrencyRate()
        );
        return $decision->agreementId === null ? null : ['product' => $product, 'price' => $decision->price];
    }

    private function onWebsite(Product $product, Store $store): bool
    {
        return in_array((int)$store->getWebsiteId(), array_map('intval', $product->getWebsiteIds()), true);
    }
}
