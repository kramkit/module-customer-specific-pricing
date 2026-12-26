<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Resolver;

use KramKit\CustomerSpecificPricing\Model\Pricing\CatalogOffers;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Catalog\Model\ResourceModel\Product;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Model\Config\Share;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\GraphQl\Model\Query\ContextInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Tax\Model\Config as TaxConfig;

class CustomerPrices implements ResolverInterface
{
    public function __construct(
        private readonly CatalogOffers $offers,
        private readonly CustomerRepositoryInterface $customers,
        private readonly Share $sharing,
        private readonly Product $products,
        private readonly StoreManagerInterface $stores,
        private readonly TaxConfig $tax
    ) {
    }

    public function resolve(
        Field $field,
        $context,
        ResolveInfo $info,
        ?array $value = null,
        ?array $args = null
    ): array {
        if (!$context instanceof ContextInterface
            || (int)$context->getUserType() !== UserContextInterface::USER_TYPE_CUSTOMER
            || (int)$context->getUserId() < 1
        ) {
            throw new GraphQlAuthorizationException(__('Sign in as a customer to see your prices.'));
        }
        $skus = $args['skus'] ?? [];
        $qty = (float)($args['quantity'] ?? 1);
        if (!$skus || count($skus) > CatalogOffers::LIMIT || count(array_unique($skus)) !== count($skus)) {
            throw new GraphQlInputException(__('Request between 1 and %1 distinct SKUs.', CatalogOffers::LIMIT));
        }
        foreach ($skus as $sku) {
            if (trim($sku) === '' || mb_strlen($sku) > 64) {
                throw new GraphQlInputException(__('Enter an exact SKU of up to 64 characters.'));
            }
        }
        if (!is_finite($qty) || $qty <= 0 || $qty >= 100000000 || round($qty, 4) !== $qty) {
            throw new GraphQlInputException(__('Enter a positive quantity with at most four decimal places.'));
        }
        $store = $this->stores->getStore();
        $customerId = (int)$context->getUserId();
        $customer = $this->customers->getById($customerId);
        if (!$store->getId() || (!$this->sharing->isGlobalScope()
            && (int)$customer->getWebsiteId() !== (int)$store->getWebsiteId())
        ) {
            throw new GraphQlAuthorizationException(__('This account cannot access this store.'));
        }
        $ids = $this->products->getProductsIdsBySkus($skus);
        $offers = $this->offers->forProducts(
            $store,
            $customerId,
            (int)$customer->getGroupId(),
            array_values($ids),
            $qty
        );
        $result = [];
        foreach ($skus as $sku) {
            $offer = $offers[$ids[$sku] ?? 0] ?? null;
            if ($offer && $offer['product']->getSku() === $sku) {
                $result[] = [
                    'sku' => $sku,
                    'quantity' => $qty,
                    'unit_price' => $offer['price'],
                    'currency' => $store->getBaseCurrencyCode(),
                    'includes_tax' => (bool)$this->tax->priceIncludesTax($store),
                ];
            }
        }
        return $result;
    }
}
