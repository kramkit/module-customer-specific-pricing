<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Pricing;

use KramKit\CustomerSpecificPricing\Model\Agreement\InputValidator;
use KramKit\CustomerSpecificPricing\Model\Config;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Model\Config\Share;
use Magento\Framework\App\Area;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

class Simulator
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly CustomerRepositoryInterface $customers,
        private readonly ProductRepositoryInterface $products,
        private readonly Emulation $emulation,
        private readonly Share $share,
        private readonly Config $config,
        private readonly InputValidator $validator,
        private readonly Eligibility $eligibility,
        private readonly AgreementLookup $lookup,
        private readonly Calculator $calculator,
        private readonly CollectionFactory $collections
    ) {
    }

    /** Simulate active agreements with the selected buyer's group, even before enabling the feature. */
    public function run(int $storeId, int $customerId, string $sku, string $qty): array
    {
        $catalog = $this->catalog($storeId, $customerId, $sku, $qty);
        $id = $catalog['product_id'];
        $breaks = $this->lookup->active($this->stores->getStore($storeId), $customerId, [$id]);
        $decision = $this->calculator->decide(
            $catalog['regular'], $catalog['native'], (float)$qty, $breaks[$id] ?? [], $catalog['currency_rate']
        );
        $result = $catalog + [
            'price' => $decision->price,
            'agreement_id' => $decision->agreementId,
            'candidates' => $decision->candidates,
        ];
        foreach ($breaks[$id] ?? [] as $row) {
            if ((int)$row['agreement_id'] === $decision->agreementId && isset($row['price_list_id'])) {
                $result['price_list_id'] = (int)$row['price_list_id'];
                break;
            }
        }
        return $result;
    }

    /** Read only the native baseline. Revision simulations supply their own agreement set. */
    public function catalog(int $storeId, int $customerId, string $sku, string $qty): array
    {
        $this->validator->validateId($storeId, 'store_id');
        $this->validateInput($customerId, $sku, $qty);
        $store = $this->stores->getStore($storeId);
        $websiteId = (int)$store->getWebsiteId();
        $group = $this->group($customerId, $websiteId);
        $this->emulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
        try {
            $product = $this->products->get($sku, false, $storeId, true);
            if ($product->getSku() !== $sku || !$this->eligibility->supports($product)
                || !in_array($websiteId, array_map('intval', $product->getWebsiteIds()), true)
            ) {
                throw new LocalizedException(__('Select an eligible exact SKU assigned to this website.'));
            }
            return $this->baseline($store, $product, $group, $qty);
        } finally {
            $this->emulation->stopEnvironmentEmulation();
        }
    }

    /**
     * One store emulation and a single product collection for a bounded demand sample.
     * Missing entries are rejected by Impact in input order so the error identifies the correct CSV row.
     *
     * @return array<int, array<string, array<string, array>>> Baselines by customer, exact SKU and quantity.
     */
    public function catalogBatch(int $storeId, array $rows): array
    {
        if (!$rows) {
            return [];
        }
        $this->validator->validateId($storeId, 'store_id');
        $store = $this->stores->getStore($storeId);
        $groups = [];
        foreach (array_unique(array_column($rows, 'customer_id')) as $buyer) {
            try {
                $groups[$buyer] = $this->group($buyer, (int)$store->getWebsiteId());
            } catch (LocalizedException) {
                continue;
            }
        }
        $this->emulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
        try {
            $collection = $this->collections->create();
            $collection->setStore($store)->addStoreFilter($store)
                ->addAttributeToFilter('sku', ['in' => array_unique(array_column($rows, 'sku'))])
                ->addAttributeToSelect('*')
                ->addTierPriceData();
            $products = [];
            foreach ($collection as $product) {
                if ($this->eligibility->supports($product)) {
                    $products[$product->getSku()] = $product;
                }
            }
            $result = [];
            foreach ($rows as $row) {
                $buyer = $row['customer_id'];
                $sku = $row['sku'];
                $qty = $row['qty'];
                if (!isset($groups[$buyer], $products[$sku]) || $products[$sku]->getSku() !== $sku) {
                    continue;
                }
                try {
                    $this->validateInput($buyer, $sku, $qty);
                    $result[$buyer][$sku][$qty] = $this->baseline($store, $products[$sku], $groups[$buyer], $qty);
                } catch (LocalizedException) {
                    continue;
                }
            }
            return $result;
        } finally {
            $this->emulation->stopEnvironmentEmulation();
        }
    }

    private function validateInput(int $customerId, string $sku, string $qty): void
    {
        $this->validator->validateId($customerId, 'customer_id');
        $this->validator->validateSku($sku);
        if (!preg_match('/\A[0-9]{1,8}(?:\.[0-9]{1,4})?\z/', $qty) || (float)$qty <= 0) {
            throw new LocalizedException(__('Enter a positive quantity with up to four decimal places.'));
        }
    }

    private function group(int $customerId, int $websiteId): int
    {
        $customer = $this->customers->getById($customerId);
        if (!$this->share->isGlobalScope() && (int)$customer->getWebsiteId() !== $websiteId) {
            throw new LocalizedException(__('The customer belongs to a different website.'));
        }
        return (int)$customer->getGroupId();
    }

    private function baseline(Store $store, Product $source, int $group, string $qty): array
    {
        // Magento mutates the final price on the product. Each buyer and quantity needs an independent copy.
        $product = clone $source;
        $product->setCustomerGroupId($group);
        $product->setFinalPrice(null);
        return [
            'enabled' => $this->config->isEnabled((int)$store->getId()),
            'currency' => $store->getBaseCurrencyCode(),
            'product_id' => (int)$product->getId(),
            'currency_rate' => (float)$store->getCurrentCurrencyRate(),
            'regular' => (float)$product->getPrice(),
            'native' => (float)$product->getFinalPrice((float)$qty),
        ];
    }
}
