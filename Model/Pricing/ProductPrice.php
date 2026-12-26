<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Pricing;

use KramKit\CustomerSpecificPricing\Model\Config;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Helper\Data as CatalogHelper;
use Magento\Catalog\Model\Product;
use Magento\Customer\Model\Session;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Tax\Model\Config as TaxConfig;

class ProductPrice
{
    public function __construct(
        private readonly Config $config,
        private readonly Session $session,
        private readonly StoreManagerInterface $stores,
        private readonly ProductRepositoryInterface $products,
        private readonly Eligibility $eligibility,
        private readonly CatalogOffers $offers,
        private readonly AgreementLookup $lookup,
        private readonly Calculator $calculator,
        private readonly PriceCurrencyInterface $currency,
        private readonly TaxConfig $tax,
        private readonly CatalogHelper $catalog,
        private readonly VariantOffer $variants
    ) {
    }

    /** A hidden variant is reachable only through its actual, accessible configurable parent. */
    public function forCurrentBuyer(int $productId, float $qty, ?int $variantId = null): ?string
    {
        $store = $this->stores->getStore();
        $buyer = $this->buyer($store);
        if (!$buyer || $qty <= 0 || $productId <= 0) {
            return null;
        }
        if ($variantId !== null) {
            $offer = $this->variants->forBuyer(
                $store, $buyer, (int)$this->session->getCustomerGroupId(), $productId, $variantId, $qty
            );
            return $offer ? $this->message($store, $offer['product'], $offer['price']) : null;
        }
        $id = $productId;
        $breaks = $this->lookup->active($store, $buyer, [$id], maxQty: $qty)[$id] ?? [];
        if (!$breaks) {
            return null;
        }
        $storeId = (int)$store->getId();
        $product = clone $this->products->getById($id, false, $storeId);
        if (!$this->eligibility->supports($product) || !$this->onWebsite($product, $store)
            || !$this->offers->canDisplay($product, $store, $buyer)
        ) {
            return null;
        }
        $product->setCustomerGroupId((int)$this->session->getCustomerGroupId());
        $product->setFinalPrice(null);
        $decision = $this->calculator->winner(
            (float)$product->getPrice(),
            (float)$product->getFinalPrice($qty),
            $qty,
            $breaks,
            (float)$store->getCurrentCurrencyRate()
        );
        return $decision->agreementId === null ? null : $this->message($store, $product, $decision->price);
    }

    /** @return array<int,string> Only discounted, public, individually saleable product cards. */
    public function listing(array $ids): array
    {
        $store = $this->stores->getStore();
        $buyer = $this->buyer($store);
        if (!$buyer) {
            return [];
        }
        $result = [];
        $offers = $this->offers->forProducts($store, $buyer, (int)$this->session->getCustomerGroupId(), $ids, 1.0);
        foreach ($offers as $id => $offer) {
            $result[$id] = $this->message($store, $offer['product'], $offer['price']);
        }
        return $result;
    }

    private function buyer(Store $store): int
    {
        if (!$this->config->isCatalogPricesEnabled((int)$store->getId()) || !$this->session->isLoggedIn()) {
            return 0;
        }
        return (int)$this->session->getCustomerId();
    }

    private function onWebsite(Product $product, Store $store): bool
    {
        return in_array((int)$store->getWebsiteId(), array_map('intval', $product->getWebsiteIds()), true);
    }

    private function message(Store $store, Product $product, float $price): string
    {
        $format = function (bool $includingTax) use ($store, $product, $price): string {
            $amount = $this->catalog->getTaxPrice($product, $price, $includingTax, roundPrice: false);
            return $this->currency->convertAndFormat($amount, false, PriceCurrencyInterface::DEFAULT_PRECISION, $store);
        };
        return match ($this->tax->getPriceDisplayType($store)) {
            TaxConfig::DISPLAY_TYPE_BOTH => (string)__('Your unit price is %1 excl. tax / %2 incl. tax', $format(false), $format(true)),
            TaxConfig::DISPLAY_TYPE_INCLUDING_TAX => (string)__('Your unit price is %1 incl. tax', $format(true)),
            default => (string)__('Your unit price is %1 excl. tax', $format(false)),
        };
    }
}
