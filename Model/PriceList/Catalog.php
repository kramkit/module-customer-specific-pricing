<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\PriceList;

use Magento\Customer\Model\Config\Share;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

/** Check the entire assignment at submission and again when publishing a reviewed revision. */
class Catalog
{
    public function __construct(
        private readonly ResourceConnection $resources,
        private readonly StoreManagerInterface $stores,
        private readonly Share $accounts
    ) {
    }

    /** @return array<string,int> Product IDs indexed by the exact submitted SKU. */
    public function validate(array $data, bool $lock): array
    {
        $websiteId = (int)$data['website_id'];
        if ($this->stores->getWebsite($websiteId)->getBaseCurrencyCode() !== $data['currency_code']) {
            throw new LocalizedException(__('The price list currency must match the website base currency.'));
        }
        $db = $this->resources->getConnection();
        $members = $db->select()->from($this->resources->getTableName('customer_entity'), ['entity_id'])
            ->where('entity_id IN (?)', $data['customer_ids'])->order('entity_id ASC')->forUpdate($lock);
        if (!$this->accounts->isGlobalScope()) {
            $members->where('website_id = ?', $websiteId);
        }
        if (count($db->fetchCol($members)) !== count($data['customer_ids'])) {
            throw new LocalizedException(__('Check that every selected customer exists and belongs to this website.'));
        }
        $skus = array_unique(array_column($data['rows'], 'sku'));
        $products = $db->select()->from(
            ['p' => $this->resources->getTableName('catalog_product_entity')], ['entity_id', 'sku']
        )->joinInner(
            ['w' => $this->resources->getTableName('catalog_product_website')], 'w.product_id = p.entity_id', []
        )->joinLeft(
            ['o' => $this->resources->getTableName('catalog_product_option')], 'o.product_id = p.entity_id', []
        )->where('w.website_id = ?', $websiteId)->where('p.sku IN (?)', $skus)
            ->where('p.type_id IN (?)', ['simple', 'virtual'])->where('p.has_options = 0')
            ->where('o.option_id IS NULL')->order('p.entity_id ASC')->forUpdate($lock);
        $ids = [];
        foreach ($db->fetchAll($products) as $product) {
            $ids[$product['sku']] = (int)$product['entity_id'];
        }
        foreach ($data['rows'] as $index => $row) {
            $id = $ids[$row['sku']] ?? null;
            if (!$id || (isset($row['product_id']) && (int)$row['product_id'] !== $id)) {
                throw new LocalizedException(__('Check the exact SKU, product options and website assignment on CSV row %1.', $index + 2));
            }
        }
        return $ids;
    }
}
