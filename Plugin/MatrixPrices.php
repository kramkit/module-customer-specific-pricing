<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Plugin;

use KramKit\CustomerSpecificPricing\Model\Config;
use KramKit\CustomerSpecificPricing\Model\Pricing\AgreementLookup;
use KramKit\CustomerSpecificPricing\Model\Pricing\BreakSchedule;
use KramKit\CustomerSpecificPricing\Model\Pricing\Calculator;
use KramKit\CustomerSpecificPricing\Model\Pricing\CatalogOffers;
use KramKit\CustomerSpecificPricing\Model\Pricing\Eligibility;
use KramKit\CustomerSpecificPricing\Model\Pricing\Visibility;
use Magento\Catalog\Helper\Data as CatalogHelper;
use Magento\Catalog\Model\Product;
use Magento\Customer\Model\Session;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Tax\Helper\Data as Tax;

/** Optional integration with the private storefront matrix. Preserve hidden prices and unpriced responses. */
class MatrixPrices
{
    public function __construct(
        private readonly Session $session,
        private readonly Config $config,
        private readonly Visibility $visibility,
        private readonly AgreementLookup $lookup,
        private readonly Eligibility $eligibility,
        private readonly Calculator $calculator,
        private readonly CatalogHelper $catalog,
        private readonly CatalogOffers $catalogOffers,
        private readonly Tax $tax,
        private readonly PriceCurrencyInterface $currency,
        private readonly BreakSchedule $schedule
    ) {
    }

    public function afterGet(
        object $subject,
        array $result,
        Product $parent,
        bool $withPrices = true,
        ?int $groupId = null
    ): array {
        $store = $parent->getStore();
        $storeId = (int)$store->getId();
        if (!$withPrices || empty($result['variants']) || !$this->config->isCatalogPricesEnabled($storeId)
            || !$this->session->isLoggedIn() || $parent->getOptions()
            || ($groupId !== null && $groupId !== (int)$this->session->getCustomerGroupId())
        ) {
            return $result;
        }
        $buyer = (int)$this->session->getCustomerId();
        if (!$this->catalogOffers->canDisplay($parent, $store, $buyer)) {
            return $result;
        }
        $keys = [];
        foreach ($result['variants'] as $index => $row) {
            if (isset($row['price']) && $row['available']) {
                $keys[(int)$row['id']] = $index;
            }
        }
        $breaks = $this->lookup->active($store, $buyer, array_keys($keys));
        if (!$breaks) {
            return $result;
        }
        $children = $parent->getTypeInstance()->getUsedProductCollection($parent);
        $children->addStoreFilter($store)->addIdFilter(array_keys($breaks))
            ->addAttributeToSelect(['price', 'tax_class_id', 'msrp', 'msrp_display_actual_price_type']);
        $includeTax = !$this->tax->displayPriceExcludingTax();
        $rate = (float)$store->getCurrentCurrencyRate();
        foreach ($children as $child) {
            $id = (int)$child->getId();
            if (!isset($keys[$id]) || !$this->eligibility->supports($child)
                || !$this->visibility->allows($storeId, $buyer, $id)
                || $child->getCanShowPrice() === false || $this->catalogOffers->isMapProtected($child)
            ) {
                continue;
            }
            $offers = [];
            $regular = (float)$child->getPrice();
            foreach ($breaks[$id] as $row) {
                $qty = ceil((float)$row['min_qty']);
                $selected = $this->calculator->winner($regular, $regular, $qty, [$row], $rate);
                if ($selected->agreementId !== null) {
                    $amount = $this->catalog->getTaxPrice($child, $selected->price, $includeTax, roundPrice: false);
                    $offers[] = ['qty' => $qty, 'price' => $this->currency->convertAndRound($amount, $store)];
                }
            }
            $index = $keys[$id];
            $result['variants'][$index] = $this->schedule->merge($result['variants'][$index], $offers);
        }
        return $result;
    }
}
