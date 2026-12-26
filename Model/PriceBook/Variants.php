<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\PriceBook;

use KramKit\CustomerSpecificPricing\Model\Config;
use KramKit\CustomerSpecificPricing\Model\Pricing\AgreementLookup;
use KramKit\CustomerSpecificPricing\Model\Pricing\CatalogOffers;
use KramKit\CustomerSpecificPricing\Model\Pricing\VariantCatalog;
use KramKit\CustomerSpecificPricing\Model\QuickOrder\Sheet;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Model\Config\Share;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Tax\Model\Config as TaxConfig;

class Variants
{
    private const SCAN_LIMIT = 500;

    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly Config $config,
        private readonly CustomerRepositoryInterface $customers,
        private readonly Share $sharing,
        private readonly AgreementLookup $lookup,
        private readonly VariantCatalog $catalog,
        private readonly Schedule $schedule,
        private readonly TaxConfig $tax
    ) {
    }

    public function page(
        int $customerId,
        string $parentSku,
        string $quantity = '1',
        int $after = 0,
        string $variantSku = '',
        int $limit = Book::PAGE_SIZE
    ): array {
        $store = $this->stores->getStore();
        if ($customerId <= 0 || !$this->config->isQuickOrderEnabled((int)$store->getId())) {
            throw new LocalizedException(__('Quick order is unavailable for this account.'));
        }
        if ($limit < 1 || $limit > Book::PAGE_SIZE || !Sheet::validQuantity($quantity)
            || $after < 0 || $after > 4294967295
            || !$this->validSku($parentSku) || ($variantSku !== '' && !$this->validSku($variantSku))
        ) {
            throw new LocalizedException(__('Check the exact parent SKU and quantity.'));
        }
        $customer = $this->customers->getById($customerId);
        if (!$this->sharing->isGlobalScope() && (int)$customer->getWebsiteId() !== (int)$store->getWebsiteId()) {
            throw new LocalizedException(__('Quick order is unavailable for this account.'));
        }
        $quantity = Schedule::quantity($quantity);
        $result = [
            'items' => [], 'next_after' => null, 'quantity' => $quantity,
            'currency' => $store->getBaseCurrencyCode(), 'includes_tax' => (bool)$this->tax->priceIncludesTax($store),
        ];
        $parent = $this->catalog->parent($store, $customerId, $parentSku);
        if (!$parent) {
            return $result;
        }
        $catalog = $this->catalog->childIds($parent, $variantSku);
        $scanned = 0;
        $last = null;
        $batch = $variantSku === '' ? $limit + 1 : CatalogOffers::LIMIT;
        do {
            $ids = $this->lookup->productIds($store, $customerId, $after, $batch, $catalog);
            if (!$ids) {
                break;
            }
            $prices = $this->lookup->active($store, $customerId, $ids);
            $choices = $this->catalog->choices($store, $customerId, (int)$customer->getGroupId(), $parent, array_keys($prices));
            foreach ($ids as $id) {
                if (!isset($choices[$id], $prices[$id])) {
                    continue;
                }
                $item = $this->schedule->item(
                    $choices[$id]['product'], $quantity, $prices[$id], (float)$store->getCurrentCurrencyRate()
                );
                if ($item === null || ($variantSku !== '' && $item['sku'] !== $variantSku)) {
                    continue;
                }
                if (count($result['items']) === $limit) {
                    $result['next_after'] = $last;
                    return $result;
                }
                $item['variant_options'] = $choices[$id]['variant_options'] ?? [];
                $result['items'][] = $item;
                $last = $id;
            }
            $scanned += count($ids);
            $after = (int)end($ids);
            if (count($ids) < $batch) {
                break;
            }
            if ($scanned >= self::SCAN_LIMIT) {
                // Expose only a cursor belonging to an offer the buyer actually saw.
                $result['next_after'] = $last;
                break;
            }
            $batch = min(CatalogOffers::LIMIT, self::SCAN_LIMIT - $scanned);
        } while (true);
        return $result;
    }

    private function validSku(string $sku): bool
    {
        return mb_check_encoding($sku, 'UTF-8') && mb_strlen($sku, 'UTF-8') <= 64
            && preg_match('/\p{Cc}|\A[\s\p{Z}]*\z/u', $sku) === 0;
    }
}
