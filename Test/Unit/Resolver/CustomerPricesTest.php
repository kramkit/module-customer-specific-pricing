<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Resolver;

use KramKit\CustomerSpecificPricing\Model\Pricing\CatalogOffers;
use KramKit\CustomerSpecificPricing\Model\Resolver\CustomerPrices;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Catalog\Model\Product as CatalogProduct;
use Magento\Catalog\Model\ResourceModel\Product;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Model\Config\Share;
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
final class CustomerPricesTest extends TestCase
{
    private CatalogOffers $offers;
    private CustomerRepositoryInterface $customers;
    private Share $sharing;
    private Product $products;
    private StoreManagerInterface $stores;
    private TaxConfig $tax;
    private CustomerPrices $resolver;

    protected function setUp(): void
    {
        $this->offers = $this->createMock(CatalogOffers::class);
        $this->customers = $this->createMock(CustomerRepositoryInterface::class);
        $this->sharing = $this->createMock(Share::class);
        $this->products = $this->createMock(Product::class);
        $this->stores = $this->createMock(StoreManagerInterface::class);
        $this->tax = $this->createMock(TaxConfig::class);
        $this->resolver = new CustomerPrices(
            $this->offers, $this->customers, $this->sharing, $this->products, $this->stores, $this->tax
        );
    }

    private function context(?int $type, ?int $id): ContextInterface
    {
        $context = $this->createMock(ContextInterface::class);
        $context->method('getUserType')->willReturn($type);
        $context->method('getUserId')->willReturn($id);
        return $context;
    }

    private function resolve($context, array $args): array
    {
        return $this->resolver->resolve(
            $this->createMock(Field::class), $context, $this->createMock(ResolveInfo::class), null, $args
        );
    }

    #[DataProvider('unauthorizedContexts')]
    public function testDeniesNonCustomerContexts(?int $type, ?int $id, bool $missing): void
    {
        $this->stores->expects(self::never())->method('getStore');
        $this->offers->expects(self::never())->method('forProducts');
        $this->expectException(GraphQlAuthorizationException::class);
        $this->resolve($missing ? null : $this->context($type, $id), ['skus' => ['A']]);
    }

    public static function unauthorizedContexts(): array
    {
        return [
            'missing context' => [null, null, true],
            'guest' => [UserContextInterface::USER_TYPE_GUEST, null, false],
            'admin' => [UserContextInterface::USER_TYPE_ADMIN, 7, false],
            'missing customer ID' => [UserContextInterface::USER_TYPE_CUSTOMER, 0, false],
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
            'empty list' => [['skus' => []]],
            'too many SKUs' => [['skus' => array_map('strval', range(1, CatalogOffers::LIMIT + 1))]],
            'duplicate SKU' => [['skus' => ['A', 'A']]],
            'blank SKU' => [['skus' => ['  ']]],
            'long Unicode SKU' => [['skus' => [str_repeat('é', 65)]]],
            'zero quantity' => [['skus' => ['A'], 'quantity' => 0]],
            'negative quantity' => [['skus' => ['A'], 'quantity' => -1]],
            'too large quantity' => [['skus' => ['A'], 'quantity' => 100000000]],
            'too precise quantity' => [['skus' => ['A'], 'quantity' => 1.00001]],
            'infinite quantity' => [['skus' => ['A'], 'quantity' => INF]],
        ];
    }

    public function testDeniesCustomerFromAnotherWebsiteWhenAccountsAreScoped(): void
    {
        $store = $this->createMock(Store::class);
        $store->method('getId')->willReturn(1);
        $store->method('getWebsiteId')->willReturn(2);
        $this->stores->method('getStore')->willReturn($store);
        $customer = $this->createMock(CustomerInterface::class);
        $customer->method('getWebsiteId')->willReturn(3);
        $this->customers->expects(self::once())->method('getById')->with(7)->willReturn($customer);
        $this->sharing->method('isGlobalScope')->willReturn(false);
        $this->products->expects(self::never())->method('getProductsIdsBySkus');
        $this->offers->expects(self::never())->method('forProducts');
        $this->expectException(GraphQlAuthorizationException::class);
        $this->resolve($this->context(UserContextInterface::USER_TYPE_CUSTOMER, 7), ['skus' => ['A']]);
    }

    public function testBatchesOffersAndReturnsOnlyExactCaseSkusInRequestOrder(): void
    {
        $store = $this->createMock(Store::class);
        $store->method('getId')->willReturn(1);
        $store->method('getBaseCurrencyCode')->willReturn('USD');
        $this->stores->method('getStore')->willReturn($store);
        $customer = $this->createMock(CustomerInterface::class);
        $customer->method('getGroupId')->willReturn(4);
        $this->customers->expects(self::once())->method('getById')->with(7)->willReturn($customer);
        $this->sharing->method('isGlobalScope')->willReturn(true);
        $this->products->expects(self::once())->method('getProductsIdsBySkus')
            ->with(['ABC', 'abc', 'Other'])->willReturn(['ABC' => 11, 'abc' => 11, 'Other' => 12]);
        $first = $this->createMock(CatalogProduct::class);
        $first->method('getSku')->willReturn('ABC');
        $other = $this->createMock(CatalogProduct::class);
        $other->method('getSku')->willReturn('Other');
        $this->offers->expects(self::once())->method('forProducts')->with($store, 7, 4, [11, 11, 12], 1.25)
            ->willReturn([11 => ['product' => $first, 'price' => 8.5], 12 => ['product' => $other, 'price' => 9.0]]);
        $this->tax->method('priceIncludesTax')->with($store)->willReturn(true);
        self::assertSame([
            ['sku' => 'ABC', 'quantity' => 1.25, 'unit_price' => 8.5, 'currency' => 'USD', 'includes_tax' => true],
            ['sku' => 'Other', 'quantity' => 1.25, 'unit_price' => 9.0, 'currency' => 'USD', 'includes_tax' => true],
        ], $this->resolve($this->context(UserContextInterface::USER_TYPE_CUSTOMER, 7), [
            'skus' => ['ABC', 'abc', 'Other'], 'quantity' => 1.25,
        ]));
    }
}
