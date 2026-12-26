<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Resolver;

use KramKit\CustomerSpecificPricing\Model\Pricing\VariantOffer;
use KramKit\CustomerSpecificPricing\Model\Resolver\CustomerVariantPrice;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Catalog\Model\ResourceModel\Product;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Model\Config\Share;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\GraphQl\Model\Query\ContextInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Tax\Model\Config as TaxConfig;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class CustomerVariantPriceTest extends TestCase
{
    private VariantOffer $offers;
    private CustomerRepositoryInterface $customers;
    private Share $sharing;
    private Product $products;
    private StoreManagerInterface $stores;
    private TaxConfig $tax;
    private CustomerVariantPrice $resolver;

    protected function setUp(): void
    {
        $this->offers = $this->createMock(VariantOffer::class);
        $this->customers = $this->createMock(CustomerRepositoryInterface::class);
        $this->sharing = $this->createMock(Share::class);
        $this->products = $this->createMock(Product::class);
        $this->stores = $this->createMock(StoreManagerInterface::class);
        $this->tax = $this->createMock(TaxConfig::class);
        $this->resolver = new CustomerVariantPrice(
            $this->offers, $this->customers, $this->sharing, $this->products, $this->stores, $this->tax
        );
    }

    private function context(int $type, int $id): ContextInterface
    {
        $context = $this->createMock(ContextInterface::class);
        $context->method('getUserType')->willReturn($type);
        $context->method('getUserId')->willReturn($id);
        return $context;
    }

    private function resolve($context, array $args): ?array
    {
        return $this->resolver->resolve(
            $this->createMock(Field::class), $context, $this->createMock(ResolveInfo::class), null, $args
        );
    }

    #[DataProvider('unauthorized')]
    public function testRequiresCustomer(int $type, int $id): void
    {
        $this->stores->expects(self::never())->method('getStore');
        $this->expectException(GraphQlAuthorizationException::class);
        $this->resolve($this->context($type, $id), ['parent_sku' => 'P', 'variant_sku' => 'V']);
    }

    public static function unauthorized(): array
    {
        return [
            [UserContextInterface::USER_TYPE_GUEST, 0],
            [UserContextInterface::USER_TYPE_ADMIN, 7],
            [UserContextInterface::USER_TYPE_CUSTOMER, 0],
        ];
    }

    #[DataProvider('invalidInputs')]
    public function testRejectsInvalidInputs(array $args): void
    {
        $this->stores->expects(self::never())->method('getStore');
        $this->expectException(GraphQlInputException::class);
        $this->resolve($this->context(UserContextInterface::USER_TYPE_CUSTOMER, 7), $args);
    }

    public static function invalidInputs(): array
    {
        return [
            [['parent_sku' => '', 'variant_sku' => 'V']],
            [['parent_sku' => 'P', 'variant_sku' => str_repeat('é', 65)]],
            [['parent_sku' => 'P', 'variant_sku' => 'V', 'quantity' => 0]],
            [['parent_sku' => 'P', 'variant_sku' => 'V', 'quantity' => 100000000]],
            [['parent_sku' => 'P', 'variant_sku' => 'V', 'quantity' => 1.00001]],
            [['parent_sku' => 'P', 'variant_sku' => 'V', 'quantity' => INF]],
        ];
    }

    private function storeAndCustomer(bool $global = true): Store
    {
        $store = $this->createMock(Store::class);
        $store->method('getId')->willReturn(1);
        $store->method('getWebsiteId')->willReturn(2);
        $store->method('getBaseCurrencyCode')->willReturn('EUR');
        $this->stores->method('getStore')->willReturn($store);
        $customer = $this->createMock(CustomerInterface::class);
        $customer->method('getWebsiteId')->willReturn(3);
        $customer->method('getGroupId')->willReturn(4);
        $this->customers->expects(self::once())->method('getById')->with(7)->willReturn($customer);
        $this->sharing->method('isGlobalScope')->willReturn($global);
        return $store;
    }

    public function testRejectsDifferentWebsiteForScopedAccounts(): void
    {
        $this->storeAndCustomer(false);
        $this->products->expects(self::never())->method('getProductsIdsBySkus');
        $this->expectException(GraphQlAuthorizationException::class);
        $this->resolve($this->context(UserContextInterface::USER_TYPE_CUSTOMER, 7), [
            'parent_sku' => 'P', 'variant_sku' => 'V',
        ]);
    }

    #[DataProvider('cases')]
    public function testExactSkusAndOffer(string $requested, bool $offerAvailable, ?array $expected): void
    {
        $store = $this->storeAndCustomer();
        $this->products->expects(self::once())->method('getProductsIdsBySkus')
            ->with(['P', $requested])->willReturn(['P' => 11, 'V' => 12]);
        $this->offers->expects($requested === 'V' ? self::once() : self::never())->method('forBuyer')
            ->with($store, 7, 4, 11, 12, 1.25)
            ->willReturn($offerAvailable ? ['price' => 8.5] : null);
        $this->tax->method('priceIncludesTax')->with($store)->willReturn(true);
        self::assertSame($expected, $this->resolve($this->context(UserContextInterface::USER_TYPE_CUSTOMER, 7), [
            'parent_sku' => 'P', 'variant_sku' => $requested, 'quantity' => 1.25,
        ]));
    }

    public static function cases(): array
    {
        return [
            'winning child' => ['V', true, [
                'sku' => 'V', 'quantity' => 1.25, 'unit_price' => 8.5, 'currency' => 'EUR', 'includes_tax' => true,
            ]],
            'no winning offer' => ['V', false, null],
            'case mismatch' => ['v', true, null],
        ];
    }

    public function testMissingProductReturnsNull(): void
    {
        $this->storeAndCustomer();
        $this->products->expects(self::once())->method('getProductsIdsBySkus')
            ->with(['P', 'V'])->willReturn(['P' => 11]);
        $this->offers->expects(self::never())->method('forBuyer');
        self::assertNull($this->resolve($this->context(UserContextInterface::USER_TYPE_CUSTOMER, 7), [
            'parent_sku' => 'P', 'variant_sku' => 'V',
        ]));
    }

    public function testParentSkuCaseMismatchReturnsNull(): void
    {
        $this->storeAndCustomer();
        $this->products->expects(self::once())->method('getProductsIdsBySkus')
            ->with(['p', 'V'])->willReturn(['P' => 11, 'V' => 12]);
        $this->offers->expects(self::never())->method('forBuyer');
        self::assertNull($this->resolve($this->context(UserContextInterface::USER_TYPE_CUSTOMER, 7), [
            'parent_sku' => 'p', 'variant_sku' => 'V',
        ]));
    }

    public function testProductRemovedDuringOfferReturnsNull(): void
    {
        $this->storeAndCustomer();
        $this->products->method('getProductsIdsBySkus')->willReturn(['P' => 11, 'V' => 12]);
        $this->offers->method('forBuyer')->willThrowException(new NoSuchEntityException(__('Missing')));
        self::assertNull($this->resolve($this->context(UserContextInterface::USER_TYPE_CUSTOMER, 7), [
            'parent_sku' => 'P', 'variant_sku' => 'V',
        ]));
    }
}
