<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Pricing;

use KramKit\CustomerSpecificPricing\Model\Config;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility as ProductVisibility;
use Magento\Framework\DB\Select;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Msrp\Helper\Data as Msrp;
use Magento\Msrp\Pricing\MsrpPriceCalculatorInterface;
use Magento\Store\Model\Store;

/** Shared display policy for customer-specific offers on publicly reachable products. */
class CatalogOffers
{
    public const LIMIT = 50;

    public function __construct(
        private readonly Config $config,
        private readonly AgreementLookup $lookup,
        private readonly Eligibility $eligibility,
        private readonly Visibility $visibility,
        private readonly CollectionFactory $collections,
        private readonly Msrp $msrp,
        private readonly MsrpPriceCalculatorInterface $msrpPrice,
        private readonly Calculator $calculator
    ) {
    }

    /** @return array<int,array{product:Product,price:float}> Winning amounts in website base currency. */
    public function forProducts(Store $store, int $buyer, int $groupId, array $ids, float $qty): array
    {
        if (!$buyer || !$ids || count($ids) > self::LIMIT || !$this->config->isEnabled((int)$store->getId())) {
            return [];
        }
        $breaks = $this->lookup->active($store, $buyer, $ids, maxQty: $qty);
        if (!$breaks) {
            return [];
        }
        $result = [];
        $rate = (float)$store->getCurrentCurrencyRate();
        foreach ($this->visibleProducts($store, $buyer, $groupId, array_keys($breaks), $qty !== 1.0) as $id => $product) {
            // Indexed final price represents one unit, not a requested quantity break.
            if ($qty !== 1.0) {
                $product->setFinalPrice(null);
            }
            $decision = $this->calculator->winner(
                (float)$product->getPrice(),
                (float)$product->getFinalPrice($qty),
                $qty,
                $breaks[$id],
                $rate
            );
            if ($decision->agreementId !== null) {
                $result[$id] = ['product' => $product, 'price' => $decision->price];
            }
        }
        return $result;
    }

    /** Filter hidden children and disabled SKUs before pagination. Final policy checks still run on the products. */
    public function standaloneIds(Store $store, string $sku): Select
    {
        $collection = $this->collections->create();
        $collection->setStore($store)
            ->addAttributeToFilter('type_id', ['in' => ['simple', 'virtual']])
            ->addAttributeToFilter('status', Status::STATUS_ENABLED)
            ->addAttributeToFilter('visibility', ['neq' => ProductVisibility::VISIBILITY_NOT_VISIBLE]);
        $select = $collection->getSelect()->reset(Select::COLUMNS)->columns(['entity_id'], 'e');
        if ($sku !== '') {
            $select->where('e.sku = ?', $sku)->where('CAST(e.sku AS BINARY) = CAST(? AS BINARY)', $sku);
        }
        return $select;
    }

    /** @return array<int,Product> Eligible standalone products indexed by their exact entity ID. */
    public function visibleProducts(Store $store, int $buyer, int $groupId, array $ids, bool $loadTiers): array
    {
        if (!$buyer || !$ids || count($ids) > self::LIMIT || !$this->config->isEnabled((int)$store->getId())) {
            return [];
        }
        $collection = $this->collections->create();
        $collection->setStore($store)->addStoreFilter($store)
            ->addIdFilter($ids)
            ->addAttributeToFilter('type_id', ['in' => ['simple', 'virtual']])
            ->addAttributeToSelect([
                'name', 'url_key', 'visibility', 'status', 'price', 'special_price', 'special_from_date', 'special_to_date',
                'tax_class_id', 'msrp', 'msrp_display_actual_price_type'
            ])
            ->addPriceData($groupId, (int)$store->getWebsiteId());
        if ($loadTiers) {
            $collection->addTierPriceDataByGroupId($groupId);
        }
        $result = [];
        foreach ($collection as $product) {
            if ($this->eligibility->supports($product) && $this->canDisplay($product, $store, $buyer)) {
                $product->setCustomerGroupId($groupId);
                $result[(int)$product->getId()] = $product;
            }
        }
        return $result;
    }

    public function canDisplay(Product $product, Store $store, int $buyer, bool $standalone = true): bool
    {
        return $product->isVisibleInCatalog()
            && (!$standalone || $product->isVisibleInSiteVisibility())
            && $product->getCanShowPrice() !== false
            && $this->visibility->allows((int)$store->getId(), $buyer, (int)$product->getId())
            && !$this->isMapProtected($product)
            && $product->isSaleable();
    }

    public function isMapProtected(Product $product): bool
    {
        // Magento also reports MAP eligibility for product types with no configured threshold.
        return $this->msrp->canApplyMsrp($product) && $this->msrpPrice->getMsrpPriceValue($product) > 0;
    }
}
