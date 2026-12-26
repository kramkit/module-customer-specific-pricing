<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Pricing;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\Store;

/** A configurable purchase always starts from an exact, accessible parent. */
class VariantCatalog
{
    public function __construct(
        private readonly ProductRepositoryInterface $products,
        private readonly CatalogOffers $offers,
        private readonly Eligibility $eligibility,
        private readonly ResourceConnection $resources,
        private readonly MetadataPool $metadata
    ) {
    }

    public function parent(Store $store, int $buyer, string $sku): ?Product
    {
        if ($buyer <= 0 || $sku === '') {
            return null;
        }
        try {
            $product = $this->products->get($sku, false, (int)$store->getId(), true);
        } catch (NoSuchEntityException) {
            return null;
        }
        if ($product->getTypeId() !== Configurable::TYPE_CODE || $product->getSku() !== $sku
            || $product->getOptions() || $product->getCustomOption('option_ids')
            || !in_array((int)$store->getWebsiteId(), array_map('intval', $product->getWebsiteIds()), true)
            || !$this->offers->canDisplay($product, $store, $buyer)
        ) {
            return null;
        }
        return $product;
    }

    /** Restrict both branches of the agreement lookup before applying the keyset limit. */
    public function childIds(Product $parent, string $sku = ''): Select
    {
        $field = $this->metadata->getMetadata(ProductInterface::class)->getLinkField();
        $select = $this->resources->getConnection()->select()->from(
            $this->resources->getTableName('catalog_product_super_link'), ['entity_id' => 'product_id']
        )->where('parent_id = ?', (int)$parent->getData($field));
        if ($sku !== '') {
            $select->joinInner(
                ['variant' => $this->resources->getTableName('catalog_product_entity')],
                'variant.entity_id = product_id',
                []
            )->where('variant.sku = ?', $sku)->where('CAST(variant.sku AS BINARY) = CAST(? AS BINARY)', $sku);
        }
        return $select;
    }

    /** @return array<int, array{product:Product,parent_id:int,super_attribute:array<int,int>,variant_options?:array}> */
    public function choices(Store $store, int $buyer, int $group, Product $parent, array $ids): array
    {
        if ($buyer <= 0 || !$ids || count($ids) > CatalogOffers::LIMIT || $parent->getTypeId() !== Configurable::TYPE_CODE) {
            return [];
        }
        $type = $parent->getTypeInstance();
        $codes = [];
        $definitions = [];
        foreach ($type->getUsedProductAttributes($parent) as $attribute) {
            $rawId = $attribute->getId();
            $code = $attribute->getAttributeCode();
            if ((!is_int($rawId) && !is_string($rawId)) || !ctype_digit((string)$rawId)) {
                return [];
            }
            $id = (int)$rawId;
            if ($id <= 0 || !is_string($code) || $code === '' || isset($codes[$id])) {
                return [];
            }
            $codes[$id] = $code;
            $definitions[$id] = $attribute;
        }
        if (!$codes) {
            return [];
        }
        $collection = $type->getUsedProductCollection($parent);
        $collection->setStore($store)->addStoreFilter($store)->addIdFilter($ids)
            ->addAttributeToSelect(array_merge(array_values($codes), [
                'name', 'visibility', 'status', 'price', 'special_price', 'special_from_date', 'special_to_date',
                'tax_class_id', 'msrp', 'msrp_display_actual_price_type'
            ]))
            ->addPriceData($group, (int)$store->getWebsiteId())
            ->addTierPriceDataByGroupId($group);
        $result = [];
        // Attribute sources can query the database. Keep repeated option lookups local to this store and batch.
        $labels = [];
        $values = [];
        foreach ($collection as $product) {
            if (!$this->eligibility->supports($product) || !$this->offers->canDisplay($product, $store, $buyer, false)) {
                continue;
            }
            $attributes = [];
            $options = [];
            foreach ($codes as $attributeId => $code) {
                $value = $product->getData($code);
                if ((!is_int($value) && !is_string($value)) || !ctype_digit((string)$value) || (int)$value < 1) {
                    continue 2;
                }
                $attributes[$attributeId] = (int)$value;
                $label = $labels[$attributeId] ??= (string)$definitions[$attributeId]->getStoreLabel((int)$store->getId());
                if ($label !== '') {
                    $text = $values[$attributeId][$value] ??= $definitions[$attributeId]->getSource()->getOptionText($value);
                    if (is_string($text) && $text !== '') {
                        $options[] = ['label' => $label, 'value' => $text];
                    }
                }
            }
            ksort($attributes);
            $product->setCustomerGroupId($group);
            $result[(int)$product->getId()] = [
                'product' => $product, 'parent_id' => (int)$parent->getId(), 'super_attribute' => $attributes,
            ];
            if ($options) {
                $result[(int)$product->getId()]['variant_options'] = $options;
            }
        }
        return $result;
    }
}
