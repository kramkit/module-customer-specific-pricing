<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Pricing;

use KramKit\CustomerSpecificPricing\Model\Config;
use KramKit\CustomerSpecificPricing\Model\Pricing\AgreementLookup;
use KramKit\CustomerSpecificPricing\Model\Pricing\Calculator;
use KramKit\CustomerSpecificPricing\Model\Pricing\CatalogOffers;
use KramKit\CustomerSpecificPricing\Model\Pricing\Eligibility;
use KramKit\CustomerSpecificPricing\Model\Pricing\VariantCatalog;
use KramKit\CustomerSpecificPricing\Model\Pricing\Visibility;
use Magento\Catalog\Api\Data\ProductCustomOptionInterface;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Configuration\Item\Option\OptionInterface;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\ConfigurableProduct\Model\ResourceModel\Product\Type\Configurable\Product\Collection;
use Magento\Eav\Model\Entity\Attribute\Source\Table;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\EntityManager\EntityMetadataInterface;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Msrp\Helper\Data as Msrp;
use Magento\Msrp\Pricing\MsrpPriceCalculatorInterface;
use Magento\Store\Model\Store;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class VariantCatalogTest extends TestCase
{
    private const BUYER = 11;
    private const GROUP = 8;
    private const SKU = 'Parent-É';
    private const RESTRICTED_ID = 52;
    private const MAP_ID = 53;

    private Store $store;
    private ProductRepositoryInterface $products;

    protected function setUp(): void
    {
        $this->store = $this->createStub(Store::class);
        $this->store->method('getId')->willReturn(3);
        $this->store->method('getWebsiteId')->willReturn(2);
        $this->products = $this->createMock(ProductRepositoryInterface::class);
    }

    public function testParentRequiresSignedInBuyerAndSku(): void
    {
        $this->products->expects(self::never())->method('get');
        $catalog = $this->catalog();
        self::assertNull($catalog->parent($this->store, 0, self::SKU));
        self::assertNull($catalog->parent($this->store, self::BUYER, ''));
    }

    public function testMissingParentReturnsNoProduct(): void
    {
        $this->products->expects(self::once())->method('get')->with(self::SKU, false, 3, true)
            ->willThrowException(new NoSuchEntityException(__('Product is missing.')));
        self::assertNull($this->catalog()->parent($this->store, self::BUYER, self::SKU));
    }

    #[DataProvider('parentPolicy')]
    public function testParentMatchesExactSkuWebsiteAndDisplayPolicy(bool $allowed, array $changes = []): void
    {
        $parent = $this->product($changes + [
            'entity_id' => 41, 'sku' => self::SKU, 'type_id' => 'configurable', 'site_visible' => true,
        ]);
        $this->products->expects(self::once())->method('get')->with(self::SKU, false, 3, true)->willReturn($parent);

        self::assertSame($allowed ? $parent : null, $this->catalog()->parent($this->store, self::BUYER, self::SKU));
    }

    public static function parentPolicy(): iterable
    {
        yield 'exact accessible parent' => [true];
        yield 'different SKU case' => [false, ['sku' => 'parent-É']];
        yield 'not configurable' => [false, ['type_id' => 'simple']];
        yield 'wrong website' => [false, ['website_ids' => [7]]];
        yield 'product custom options' => [false, ['has_configured_options' => true]];
        yield 'runtime custom option selection' => [false, ['has_selected_options' => true]];
        yield 'not individually visible' => [false, ['site_visible' => false]];
        yield 'permissions deny buyer' => [false, ['entity_id' => self::RESTRICTED_ID]];
        yield 'MAP-protected price' => [false, ['entity_id' => self::MAP_ID]];
    }

    #[DataProvider('linkFields')]
    public function testChildIdQueryUsesParentLinkFieldAndOptionalExactSku(string $field, int $parentId, string $sku): void
    {
        $parent = $this->product(['entity_id' => 41, 'row_id' => 91]);
        $metadata = $this->createMock(MetadataPool::class);
        $entity = $this->createStub(EntityMetadataInterface::class);
        $entity->method('getLinkField')->willReturn($field);
        $metadata->expects(self::once())->method('getMetadata')->with(ProductInterface::class)->willReturn($entity);
        $resources = $this->createMock(ResourceConnection::class);
        $connection = $this->createMock(AdapterInterface::class);
        $select = $this->createMock(Select::class);
        $resources->expects(self::exactly($sku === '' ? 1 : 2))->method('getTableName')
            ->willReturnCallback(static fn (string $table): string => 'test_' . $table);
        $resources->expects(self::once())->method('getConnection')->willReturn($connection);
        $connection->expects(self::once())->method('select')->willReturn($select);
        $select->expects(self::once())->method('from')
            ->with('test_catalog_product_super_link', ['entity_id' => 'product_id'])->willReturnSelf();
        $predicates = [];
        $select->expects(self::exactly($sku === '' ? 1 : 3))->method('where')
            ->willReturnCallback(static function (string $condition, int|string $value) use (&$predicates, $select): Select {
                $predicates[] = [$condition, $value];
                return $select;
            });
        $join = $select->expects($sku === '' ? self::never() : self::once())->method('joinInner');
        $join->with(['variant' => 'test_catalog_product_entity'], 'variant.entity_id = product_id', [])->willReturnSelf();

        self::assertSame($select, $this->catalog($resources, $metadata)->childIds($parent, $sku));
        $expected = [['parent_id = ?', $parentId]];
        if ($sku !== '') {
            $expected[] = ['variant.sku = ?', $sku];
            $expected[] = ['CAST(variant.sku AS BINARY) = CAST(? AS BINARY)', $sku];
        }
        self::assertSame($expected, $predicates);
    }

    public static function linkFields(): iterable
    {
        yield 'entity ID' => ['entity_id', 41, ''];
        yield 'staging row ID' => ['row_id', 91, ''];
        yield 'exact variant SKU' => ['row_id', 91, 'Variant-É'];
    }

    public function testChoicesSkipInvalidInputsAndParentsWithoutConfigurableAttributes(): void
    {
        $type = $this->createMock(Configurable::class);
        $parent = $this->product(['entity_id' => 41, 'type_id' => 'configurable'], $type);
        $type->expects(self::once())->method('getUsedProductAttributes')->with($parent)->willReturn([]);
        $type->expects(self::never())->method('getUsedProductCollection');

        $catalog = $this->catalog();
        self::assertSame([], $catalog->choices($this->store, 0, self::GROUP, $parent, [51]));
        self::assertSame([], $catalog->choices($this->store, self::BUYER, self::GROUP, $parent, []));
        self::assertSame([], $catalog->choices($this->store, self::BUYER, self::GROUP, $parent, range(1, 51)));
        self::assertSame([], $catalog->choices($this->store, self::BUYER, self::GROUP, $this->product([]), [51]));
        self::assertSame([], $catalog->choices($this->store, self::BUYER, self::GROUP, $parent, [51]));
    }

    #[DataProvider('invalidAttributes')]
    public function testChoicesSkipMalformedConfigurableAttributeDefinitions(string $id, string $code): void
    {
        $type = $this->createMock(Configurable::class);
        $parent = $this->product(['entity_id' => 41, 'type_id' => 'configurable'], $type);
        $type->expects(self::once())->method('getUsedProductAttributes')->with($parent)->willReturn([
            $this->attribute('6', 'size'),
            $this->attribute($id, $code),
        ]);
        $type->expects(self::never())->method('getUsedProductCollection');

        self::assertSame([], $this->catalog()->choices($this->store, self::BUYER, self::GROUP, $parent, [51]));
    }

    public static function invalidAttributes(): iterable
    {
        yield 'zero ID' => ['0', 'color'];
        yield 'negative ID' => ['-1', 'color'];
        yield 'mixed ID' => ['7bad', 'color'];
        yield 'duplicate ID' => ['6', 'color'];
        yield 'empty code' => ['98', ''];
    }

    public function testChoicesRequireValidOptionsAndApplyPricePolicyToLinkedChildren(): void
    {
        $type = $this->createMock(Configurable::class);
        $parent = $this->product(['entity_id' => 41, 'type_id' => 'configurable'], $type);
        $type->expects(self::once())->method('getUsedProductAttributes')->with($parent)->willReturn([
            $this->attribute('98', 'color', 'Couleur', [8 => 'Bleu', 9 => '']),
            $this->attribute('7', 'size', 'Taille', [3 => ['Ambiguë'], 4 => 'Grande']),
        ]);
        $children = [
            51 => ['color' => '008'],
            self::RESTRICTED_ID => [],
            self::MAP_ID => [],
            54 => ['has_options' => 1],
            55 => ['has_selected_options' => true],
            56 => ['size' => '0'],
            57 => ['size' => -2],
            58 => ['size' => null],
            59 => ['size' => '1.5'],
            60 => ['size' => true],
            61 => ['size' => ' 5'],
            62 => ['type_id' => 'bundle'],
            63 => ['catalog_visible' => false],
            64 => ['can_show_price' => false],
            65 => ['type_id' => 'virtual', 'color' => 9, 'size' => '4'],
        ];
        $products = [];
        foreach ($children as $id => $changes) {
            $products[$id] = $this->product($changes + ['entity_id' => (string)$id, 'color' => 8, 'size' => 3]);
        }
        $ids = array_keys($products);
        $collection = $this->createMock(Collection::class);
        $type->expects(self::once())->method('getUsedProductCollection')->with($parent)->willReturn($collection);
        $collection->expects(self::once())->method('setStore')->with($this->store)->willReturnSelf();
        $collection->expects(self::once())->method('addStoreFilter')->with($this->store)->willReturnSelf();
        $collection->expects(self::once())->method('addIdFilter')->with($ids)->willReturnSelf();
        $collection->expects(self::once())->method('addAttributeToSelect')->with(self::callback(static fn (array $fields) =>
            array_diff(['color', 'size', 'name', 'status', 'msrp', 'msrp_display_actual_price_type'], $fields) === []
        ))->willReturnSelf();
        $collection->expects(self::once())->method('addPriceData')->with(self::GROUP, 2)->willReturnSelf();
        $collection->expects(self::once())->method('addTierPriceDataByGroupId')->with(self::GROUP)->willReturnSelf();
        $collection->expects(self::once())->method('getIterator')->willReturn(new \ArrayIterator($products));

        $choices = $this->catalog()->choices($this->store, self::BUYER, self::GROUP, $parent, $ids);

        self::assertSame([
            51 => [
                'product' => $products[51], 'parent_id' => 41, 'super_attribute' => [7 => 3, 98 => 8],
                'variant_options' => [['label' => 'Couleur', 'value' => 'Bleu']],
            ],
            65 => [
                'product' => $products[65], 'parent_id' => 41, 'super_attribute' => [7 => 4, 98 => 9],
                'variant_options' => [['label' => 'Taille', 'value' => 'Grande']],
            ],
        ], $choices);
        self::assertSame(self::GROUP, $products[51]->getData('customer_group_id'));
        self::assertSame(self::GROUP, $products[65]->getData('customer_group_id'));
    }

    private function catalog(?ResourceConnection $resources = null, ?MetadataPool $metadata = null): VariantCatalog
    {
        $eligibility = new Eligibility();
        $visibility = $this->createStub(Visibility::class);
        $visibility->method('allows')->willReturnCallback(static fn (int $store, int $buyer, int $product): bool =>
            $store === 3 && $buyer === self::BUYER && $product !== self::RESTRICTED_ID);
        $msrp = $this->createStub(Msrp::class);
        $msrp->method('canApplyMsrp')->willReturnCallback(static fn (Product $product): bool =>
            (int)$product->getId() === self::MAP_ID);
        $msrpPrice = $this->createStub(MsrpPriceCalculatorInterface::class);
        $msrpPrice->method('getMsrpPriceValue')->willReturn(40.0);
        $offers = new CatalogOffers(
            $this->createStub(Config::class),
            $this->createStub(AgreementLookup::class),
            $eligibility,
            $visibility,
            $this->createStub(CollectionFactory::class),
            $msrp,
            $msrpPrice,
            new Calculator()
        );

        return new VariantCatalog(
            $this->products,
            $offers,
            $eligibility,
            $resources ?? $this->createStub(ResourceConnection::class),
            $metadata ?? $this->createStub(MetadataPool::class)
        );
    }

    private function product(array $data, ?Configurable $type = null): Product
    {
        $product = $this->createPartialMock(Product::class, [
            'getSku', 'getWebsiteIds', 'getTypeInstance', 'isVisibleInCatalog', 'isVisibleInSiteVisibility', 'isSaleable',
        ]);
        $product->setData($data + ['type_id' => 'simple']);
        $product->method('getSku')->willReturn($data['sku'] ?? 'Variant');
        $product->method('getWebsiteIds')->willReturn($data['website_ids'] ?? ['2']);
        $product->method('getTypeInstance')->willReturn($type);
        $product->method('isVisibleInCatalog')->willReturn($data['catalog_visible'] ?? true);
        $product->method('isVisibleInSiteVisibility')->willReturn($data['site_visible'] ?? false);
        $product->method('isSaleable')->willReturn(true);
        if ($data['has_configured_options'] ?? false) {
            $product->setOptions([$this->createStub(ProductCustomOptionInterface::class)]);
        }
        if ($data['has_selected_options'] ?? false) {
            $product->setCustomOptions(['option_ids' => $this->createStub(OptionInterface::class)]);
        }
        return $product;
    }

    private function attribute(string $id, string $code, string $label = '', array $options = []): Attribute
    {
        $attribute = $this->createStub(Attribute::class);
        $attribute->method('getId')->willReturn($id);
        $attribute->method('getAttributeCode')->willReturn($code);
        $attribute->method('getStoreLabel')->willReturnCallback(static function (int $store) use ($label): string {
            self::assertSame(3, $store);
            return $label;
        });
        $source = $this->createStub(Table::class);
        $source->method('getOptionText')->willReturnCallback(static fn (int|string $value): mixed => $options[(int)$value] ?? false);
        $attribute->method('getSource')->willReturn($source);
        return $attribute;
    }
}
