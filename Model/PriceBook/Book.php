<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\PriceBook;

use KramKit\CustomerSpecificPricing\Model\Config;
use KramKit\CustomerSpecificPricing\Model\Pricing\AgreementLookup;
use KramKit\CustomerSpecificPricing\Model\Pricing\CatalogOffers;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Model\Config\Share;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Tax\Model\Config as TaxConfig;

/** Each transport supplies only its authenticated identity. Recheck website and group on every request. */
class Book
{
    public const PAGE_SIZE = 20;
    private const SCAN_LIMIT = 500;
    private const EXPORT_PRODUCTS = 1000;
    private const EXPORT_RECORDS = 10000;

    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly Config $config,
        private readonly CustomerRepositoryInterface $customers,
        private readonly Share $sharing,
        private readonly AgreementLookup $lookup,
        private readonly CatalogOffers $offers,
        private readonly Schedule $schedule,
        private readonly TaxConfig $tax
    ) {
    }

    public function page(
        int $customerId,
        string $quantity = '1',
        string $sku = '',
        int $after = 0,
        int $limit = self::PAGE_SIZE
    ): array {
        if ($limit < 1 || $limit > self::PAGE_SIZE || $after < 0 || $after > 4294967295) {
            throw new LocalizedException(__('Choose a valid price book page.'));
        }
        return $this->read($customerId, $quantity, $sku, $after, $limit, false);
    }

    /** Build a complete bounded export before writing any response bytes. */
    public function download(int $customerId, string $quantity = '1', string $sku = ''): array
    {
        return $this->read($customerId, $quantity, $sku, 0, self::EXPORT_PRODUCTS, true);
    }

    private function read(
        int $customerId,
        string $quantity,
        string $sku,
        int $after,
        int $limit,
        bool $download
    ): array {
        $store = $this->stores->getStore();
        if ($customerId < 1 || !$this->config->isPriceBookEnabled((int)$store->getId())) {
            throw new LocalizedException(__('My Prices is unavailable for this account.'));
        }
        if (!preg_match('/\A[0-9]{1,8}(?:\.[0-9]{1,4})?\z/', $quantity) || (float)$quantity <= 0) {
            throw new LocalizedException(__('Enter a positive quantity with up to four decimal places.'));
        }
        if ($sku !== '' && (!mb_check_encoding($sku, 'UTF-8') || mb_strlen($sku, 'UTF-8') > 64
            || preg_match('/\p{Cc}|\A\s*\z/u', $sku))
        ) {
            throw new LocalizedException(__('Enter an exact SKU of up to 64 characters.'));
        }
        $customer = $this->customers->getById($customerId);
        if (!$this->sharing->isGlobalScope() && (int)$customer->getWebsiteId() !== (int)$store->getWebsiteId()) {
            throw new LocalizedException(__('My Prices is unavailable for this account.'));
        }
        $quantity = Schedule::quantity($quantity);
        $result = [
            'items' => [], 'next_after' => null, 'quantity' => $quantity,
            'currency' => $store->getBaseCurrencyCode(), 'includes_tax' => (bool)$this->tax->priceIncludesTax($store),
        ];
        $catalog = $this->offers->standaloneIds($store, $sku);
        $records = 0;
        $lastVisible = null;
        $scanned = 0;
        // A dense page needs only one visible offer beyond the requested items.
        $batch = $sku === '' ? ($download ? CatalogOffers::LIMIT : $limit + 1) : 1;
        do {
            $ids = $this->lookup->productIds($store, $customerId, $after, $batch, $catalog);
            if (!$ids) {
                break;
            }
            $scanned += count($ids);
            $prices = $this->lookup->active($store, $customerId, $ids);
            $products = $this->offers->visibleProducts(
                $store, $customerId, (int)$customer->getGroupId(), array_keys($prices), true
            );
            // Keep keyset order even when the product collection uses another sort order.
            foreach ($ids as $id) {
                $product = $products[$id] ?? null;
                if (!$product || !isset($prices[$id]) || ($sku !== '' && $product->getSku() !== $sku)) {
                    continue;
                }
                $item = $this->schedule->item($product, $quantity, $prices[$id], (float)$store->getCurrentCurrencyRate());
                if ($item === null) {
                    continue;
                }
                if ($download) {
                    $records += 1 + count($item['breaks']);
                    if ($records > self::EXPORT_RECORDS || count($result['items']) === $limit) {
                        throw new LocalizedException(__('Download one page at a time for large price books.'));
                    }
                    // Release the full catalog model after each batch.
                    unset($item['product']);
                }
                if (count($result['items']) === $limit) {
                    $result['next_after'] = $lastVisible;
                    return $result;
                }
                $result['items'][] = $item;
                $lastVisible = $id;
            }
            $after = (int)end($ids);
            if ($sku !== '' || count($ids) < $batch) {
                break;
            }
            // Never turn restricted or hidden entity IDs into public cursors.
            if ($download) {
                if ($scanned >= self::EXPORT_PRODUCTS * 2) {
                    throw new LocalizedException(__('Download one page at a time for large price books.'));
                }
                continue;
            }
            if ($scanned >= self::SCAN_LIMIT) {
                if ($lastVisible === null) {
                    throw new LocalizedException(__('Enter an exact SKU to narrow this price search.'));
                }
                $result['next_after'] = $lastVisible;
                break;
            }
            $batch = min(CatalogOffers::LIMIT, self::SCAN_LIMIT - $scanned);
        } while (true);

        return $result;
    }
}
