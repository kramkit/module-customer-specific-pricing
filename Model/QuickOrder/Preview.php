<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\QuickOrder;

use KramKit\CustomerSpecificPricing\Model\PriceBook\Schedule;
use KramKit\CustomerSpecificPricing\Model\Pricing\AgreementLookup;
use KramKit\CustomerSpecificPricing\Model\Pricing\Calculator;
use KramKit\CustomerSpecificPricing\Model\Pricing\CatalogOffers;
use KramKit\CustomerSpecificPricing\Model\Pricing\QuoteTarget;
use KramKit\CustomerSpecificPricing\Model\Pricing\VariantCatalog;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product as Products;
use Magento\CatalogInventory\Api\StockStateInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Model\Config\Share;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Tax\Model\Config as TaxConfig;

/** Estimate each resulting line without changing the cart. Never expose losing terms or restricted product details. */
class Preview
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly CustomerRepositoryInterface $customers,
        private readonly Share $sharing,
        private readonly Products $products,
        private readonly AgreementLookup $lookup,
        private readonly CatalogOffers $offers,
        private readonly Calculator $calculator,
        private readonly StockStateInterface $stock,
        private readonly TaxConfig $tax,
        private readonly VariantCatalog $variants,
        private readonly QuoteTarget $quoteTarget
    ) {
    }

    /**
     * @param list<array{line:int,sku:string,qty:string,parent_sku?:string}> $lines Validated by Sheet.
     * @return array{review:array,targets:array,cart:array} Only review is intended for the buyer.
     */
    public function build(int $customerId, Quote $quote, array $lines): array
    {
        $store = $this->stores->getStore();
        if ($customerId < 1 || !$lines || count($lines) > Sheet::MAX_LINES
            || (int)$quote->getCustomerId() !== $customerId || $quote->getCustomerIsGuest()
            || $quote->getIsMultiShipping() || (int)$quote->getStoreId() !== (int)$store->getId()
            || ($quote->getId() && $quote->getIsActive() !== null && !$quote->getIsActive())
        ) {
            throw new LocalizedException(__('Review your cart before starting a quick order.'));
        }
        $buyer = $this->customers->getById($customerId);
        if (!$this->sharing->isGlobalScope() && (int)$buyer->getWebsiteId() !== (int)$store->getWebsiteId()) {
            throw new LocalizedException(__('My Prices is unavailable for this account.'));
        }

        $ids = $this->products->getProductsIdsBySkus(array_column($lines, 'sku'));
        $prices = $this->lookup->active($store, $customerId, array_values($ids));
        $group = (int)$buyer->getGroupId();
        $choices = $this->selections($store, $customerId, $group, $lines, $ids, $prices);
        $visible = $this->offers->visibleProducts(
            $store, $customerId, $group, array_keys(array_diff_key($prices, $choices)), true
        );
        $cart = [];
        $existing = [];
        foreach ($quote->getAllItems() as $item) {
            $id = (int)$item->getProductId();
            $quantity = Schedule::quantity((string)$item->getQty());
            $cart[(int)$item->getId()] = [$id, $quantity, $item->getCustomPrice(), $item->getOriginalCustomPrice()];
            $parent = $item->getParentItem();
            if (isset($choices[$id])) {
                // Magento stores the selected child with a multiplier and the actual quantity on its parent.
                $existing[$id] = !isset($existing[$id]) && $parent
                    && (int)$parent->getProductId() === $choices[$id]['parent_id']
                    && (int)$this->quoteTarget->product($parent)?->getId() === $id
                    ? Schedule::quantity((string)$parent->getQty()) : false;
                $cart[(int)$item->getId()][] = (int)$parent?->getId();
                continue;
            }
            $existing[$id] = isset($existing[$id]) || $parent || $item->getParentItemId()
                || $item->hasCustomPrice() || $item->hasOriginalCustomPrice() ? false : $quantity;
        }
        ksort($cart);
        $review = [
            'items' => [], 'currency' => $store->getBaseCurrencyCode(),
            'includes_tax' => (bool)$this->tax->priceIncludesTax($store), 'total' => '0.0000',
        ];
        $targets = [];
        $alternative = [];
        $savings = '0.0000';
        foreach ($lines as $line) {
            $id = (int)($ids[$line['sku']] ?? 0);
            $choice = $choices[$id] ?? null;
            $product = isset($line['parent_sku']) ? ($choice['product'] ?? null) : ($visible[$id] ?? null);
            [$row, $target] = $this->evaluate(
                $store, $line, $id, $product, $prices[$id] ?? [],
                isset($targets[$id]) ? false : ($existing[$id] ?? '0')
            );
            if (isset($line['parent_sku'])) {
                $row['parent_sku'] = $line['parent_sku'];
                if ($target !== null) {
                    $row['parent_name'] = $choice['parent_name'];
                    $row['variant_options'] = $choice['variant_options'] ?? [];
                    $target['parent_id'] = $choice['parent_id'];
                    $target['super_attribute'] = $choice['super_attribute'];
                }
            }
            $review['items'][] = $row;
            if ($target === null) {
                continue;
            }
            $targets[$id] = $target;
            $review['total'] = bcadd($review['total'], $row['total'], 4);
            $savings = bcadd($savings, $row['suggestion']['saving'] ?? '0', 4);
            $alternative[] = ['qty' => $row['suggestion']['qty'] ?? $line['qty']] + $line;
        }
        if (count($targets) !== count($lines)) {
            $review['total'] = null;
            $targets = [];
        } elseif (bccomp($savings, '0', 4) > 0) {
            $review['alternative'] = [
                'sheet' => Sheet::render($alternative), 'saving' => $savings, 'total' => bcsub($review['total'], $savings, 4),
            ];
        }
        return [
            'review' => $review,
            'targets' => $targets,
            'cart' => [(int)$quote->getId(), $cart, (string)$quote->getCouponCode(), $store->getCurrentCurrencyCode()],
        ];
    }

    /** Resolve each requested parent once and only examine children with an active agreement. */
    private function selections(Store $store, int $buyer, int $group, array $lines, array $ids, array $prices): array
    {
        $groups = [];
        foreach ($lines as $line) {
            $id = (int)($ids[$line['sku']] ?? 0);
            if (isset($line['parent_sku'], $prices[$id])) {
                $groups[$line['parent_sku']][] = $id;
            }
        }
        $choices = [];
        foreach ($groups as $sku => $children) {
            $parent = $this->variants->parent($store, $buyer, (string)$sku);
            if (!$parent) {
                continue;
            }
            foreach ($this->variants->choices($store, $buyer, $group, $parent, $children) as $id => $choice) {
                $choices[$id] = $choice + ['parent_name' => (string)$parent->getName()];
            }
        }
        return $choices;
    }

    private function evaluate(
        Store $store,
        array $line,
        int $id,
        ?Product $product,
        array $prices,
        string|false $existing
    ): array {
        $row = [
            'line' => $line['line'], 'sku' => $line['sku'], 'qty' => $line['qty'], 'name' => '',
            'existing' => '0', 'quantity' => $line['qty'], 'unit_price' => null, 'total' => null,
            'error' => (string)__('Check the exact SKU and quantity in My Prices. No eligible price is available.'),
        ];
        if (!$product || (string)$product->getSku() !== $line['sku'] || !$prices) {
            return [$row, null];
        }
        if ($existing === false) {
            $row['error'] = (string)__('Review this item in your cart before adding it again.');
            return [$row, null];
        }
        $quantity = Schedule::quantity(bcadd($existing, $line['qty'], 4));
        if (bccomp($quantity, '100000000', 4) >= 0) {
            $row['error'] = (string)__('Reduce the quantity for this item.');
            return [$row, null];
        }

        $rate = (float)$store->getCurrentCurrencyRate();
        $product->setFinalPrice(null);
        $decision = $this->calculator->winner(
            (float)$product->getPrice(), (float)$product->getFinalPrice((float)$quantity),
            (float)$quantity, $prices, $rate
        );
        if ($decision->agreementId === null) {
            return [$row, null];
        }
        $row['name'] = (string)$product->getName();
        $row['existing'] = $existing;
        $row['quantity'] = $quantity;
        $websiteId = (int)$store->getWebsiteId();
        if (!$this->available($websiteId, $id, $quantity, $existing)) {
            $row['error'] = (string)__('This quantity is unavailable. Check stock and quantity increments.');
            return [$row, null];
        }
        $row['error'] = '';
        $row['unit_price'] = number_format($decision->price, 4, '.', '');
        $row['total'] = $this->total($row['unit_price'], $quantity);
        $target = [
            'qty' => $line['qty'], 'quantity' => $quantity, 'price' => $row['unit_price'],
            'agreement_id' => $decision->agreementId,
        ];

        // Check the nearest higher threshold only. Never change the requested quantity automatically.
        $next = null;
        foreach ($prices as $term) {
            $min = (string)$term['min_qty'];
            if (bccomp($min, $quantity, 4) > 0 && ($next === null || bccomp($min, $next, 4) < 0)) {
                $next = Schedule::quantity($min);
            }
        }
        if ($next !== null) {
            $product->setFinalPrice(null);
            $higher = $this->calculator->winner(
                (float)$product->getPrice(), (float)$product->getFinalPrice((float)$next), (float)$next, $prices, $rate
            );
            $amount = number_format($higher->price, 4, '.', '');
            $saving = bcsub($row['total'], $this->total($amount, $next), 4);
            if ($higher->agreementId !== null && bccomp($saving, '0', 4) > 0
                && $this->available($websiteId, $id, $next, $existing)
            ) {
                $row['suggestion'] = [
                    'quantity' => $next, 'qty' => Schedule::quantity(bcsub($next, $existing, 4)),
                    'unit_price' => $amount, 'saving' => $saving,
                ];
            }
        }
        return [$row, $target];
    }

    private function available(int $websiteId, int $id, string $quantity, string $existing): bool
    {
        return !$this->stock->checkQuoteItemQty(
            $id, (float)$quantity, (float)$quantity, (float)$existing, $websiteId
        )->getHasError();
    }

    private function total(string $unitPrice, string $quantity): string
    {
        // Match Magento's base subtotal rounding order while retaining the original four-decimal offer.
        $unit = bcadd($unitPrice, '0.005', 2);
        $rounded = bcadd(bcmul($unit, $quantity, 6), '0.005', 2);
        return bcadd($rounded, '0', 4);
    }
}
