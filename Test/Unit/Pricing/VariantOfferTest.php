<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Pricing;

use KramKit\CustomerSpecificPricing\Model\Config;
use KramKit\CustomerSpecificPricing\Model\Pricing\AgreementLookup;
use KramKit\CustomerSpecificPricing\Model\Pricing\Calculator;
use KramKit\CustomerSpecificPricing\Model\Pricing\CatalogOffers;
use KramKit\CustomerSpecificPricing\Model\Pricing\Eligibility;
use KramKit\CustomerSpecificPricing\Model\Pricing\VariantOffer;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\ConfigurableProduct\Model\ResourceModel\Product\Type\Configurable as VariantLinks;
use Magento\Store\Model\Store;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class VariantOfferTest extends TestCase
{
    private Config $config;
    private ProductRepositoryInterface $products;
    private Eligibility $eligibility;
    private CatalogOffers $offers;
    private AgreementLookup $lookup;
    private VariantLinks $links;
    private Store $store;
    private Product $parent;
    private Product $child;
    private VariantOffer $service;

    protected function setUp(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->products = $this->createMock(ProductRepositoryInterface::class);
        $this->eligibility = $this->createMock(Eligibility::class);
        $this->offers = $this->createMock(CatalogOffers::class);
        $this->lookup = $this->createMock(AgreementLookup::class);
        $this->links = $this->createMock(VariantLinks::class);
        $this->store = $this->createMock(Store::class);
        $this->store->method('getId')->willReturn(1);
        $this->store->method('getWebsiteId')->willReturn(2);
        $this->store->method('getCurrentCurrencyRate')->willReturn(1.0);
        $this->parent = $this->createMock(Product::class);
        $this->child = $this->createMock(Product::class);
        $this->service = new VariantOffer(
            $this->config, $this->products, $this->eligibility, $this->offers,
            $this->lookup, new Calculator(), $this->links
        );
    }

    public function testRejectsDisabledScopeAndInvalidIdsBeforeLookup(): void
    {
        $this->config->method('isEnabled')->willReturn(false);
        $this->lookup->expects(self::never())->method('active');
        self::assertNull($this->service->forBuyer($this->store, 7, 4, 11, 12, 1));
        self::assertNull($this->service->forBuyer($this->store, 0, 4, 11, 12, 1));
        self::assertNull($this->service->forBuyer($this->store, 7, 4, 11, 0, 1));
    }

    #[DataProvider('relationships')]
    public function testRejectsUnrelatedAndSelfParents(int $parent, array $linked): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->lookup->method('active')->willReturn([12 => [['agreement_id' => 3]]]);
        $this->links->method('getParentIdsByChild')->willReturn($linked);
        $this->products->expects(self::never())->method('getById');
        self::assertNull($this->service->forBuyer($this->store, 7, 4, $parent, 12, 1));
    }

    public static function relationships(): array
    {
        return [[11, [13]], [12, [12]]];
    }

    #[DataProvider('denied')]
    public function testEnforcesParentAndChildPolicy(string $denial): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->lookup->expects(self::once())->method('active')->with($this->store, 7, [12])->willReturn([
            12 => [['agreement_id' => 3]],
        ]);
        $this->links->method('getParentIdsByChild')->with(12)->willReturn([11]);
        $this->products->method('getById')->willReturnCallback(
            fn ($id) => $id === 11 ? $this->parent : $this->child
        );
        $this->parent->method('getTypeId')->willReturn($denial === 'parent type' ? 'simple' : 'configurable');
        $this->parent->method('getOptions')->willReturn($denial === 'parent options' ? [1] : []);
        $this->parent->method('getWebsiteIds')->willReturn($denial === 'parent website' ? [3] : [2]);
        $this->child->method('getWebsiteIds')->willReturn($denial === 'child website' ? [3] : [2]);
        $this->eligibility->method('supports')->willReturn($denial !== 'child eligibility');
        $this->offers->method('canDisplay')->willReturnCallback(
            static fn ($product, $store, $buyer, $standalone = true) =>
                $standalone ? $denial !== 'parent visibility' : $denial !== 'child visibility'
        );
        self::assertNull($this->service->forBuyer($this->store, 7, 4, 11, 12, 1));
    }

    public static function denied(): array
    {
        return [
            ['parent type'], ['parent options'], ['parent website'], ['parent visibility'],
            ['child website'], ['child eligibility'], ['child visibility'],
        ];
    }

    #[DataProvider('nativePrices')]
    public function testUsesGroupNativePriceAndQuantityBeforeSelectingAgreement(float $native, bool $wins): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->lookup->method('active')->willReturn([
            12 => [['agreement_id' => 3, 'min_qty' => '5.0000', 'price_type' => 'fixed', 'price_value' => '80.0000']],
        ]);
        $this->links->method('getParentIdsByChild')->willReturn([11]);
        $this->products->method('getById')->willReturnCallback(
            fn ($id) => $id === 11 ? $this->parent : $this->child
        );
        $this->parent->method('getTypeId')->willReturn('configurable');
        $this->parent->method('getOptions')->willReturn([]);
        $this->parent->method('getWebsiteIds')->willReturn([2]);
        $this->child->method('getWebsiteIds')->willReturn([2]);
        $this->eligibility->method('supports')->willReturn(true);
        $this->offers->expects(self::exactly(2))->method('canDisplay')->willReturn(true);
        $this->child->method('getPrice')->willReturn(100);
        $this->child->expects(self::once())->method('getFinalPrice')->with(6.0)->willReturn($native);
        $result = $this->service->forBuyer($this->store, 7, 4, 11, 12, 6);
        if ($wins) {
            self::assertSame(80.0, $result['price']);
        } else {
            self::assertNull($result);
        }
    }

    public static function nativePrices(): array
    {
        return [[90.0, true], [70.0, false], [80.0, false]];
    }
}
