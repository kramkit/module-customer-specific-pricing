<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Adminhtml;

use KramKit\CustomerSpecificPricing\Block\Adminhtml\Button\ProductPrices;
use KramKit\CustomerSpecificPricing\Model\Pricing\Eligibility;
use Magento\Backend\Model\UrlInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Registry;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class ProductPricesButtonTest extends TestCase
{
    #[DataProvider('hidden')]
    public function testHidesUnsupportedOrUnauthorizedProducts(bool $allowed, ?int $id, string $type): void
    {
        $authorization = $this->createMock(AuthorizationInterface::class);
        $authorization->expects(self::once())->method('isAllowed')
            ->with('KramKit_CustomerSpecificPricing::view')->willReturn($allowed);
        $product = $id === null ? null : $this->product($id, $type, 'SKU');
        $registry = $this->createMock(Registry::class);
        $registry->expects($allowed ? self::once() : self::never())->method('registry')
            ->with('current_product')->willReturn($product);
        $url = $this->createMock(UrlInterface::class);
        $url->expects(self::never())->method('getUrl');
        self::assertSame([], (new ProductPrices($registry, $authorization, $url, new Eligibility()))->getButtonData());
    }

    public static function hidden(): array
    {
        return [
            [false, 7, 'simple'], [true, null, 'simple'], [true, 0, 'simple'],
            [true, 7, 'configurable'], [true, 7, 'bundle'],
        ];
    }

    private function product(int $id, string $type, string $sku): Product
    {
        $product = $this->getMockBuilder(Product::class)->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getTypeId', 'getSku', 'getCustomOption'])->getMock();
        $product->method('getId')->willReturn($id);
        $product->method('getTypeId')->willReturn($type);
        $product->method('getSku')->willReturn($sku);
        $product->method('getCustomOption')->willReturn(null);
        return $product;
    }

    public function testHidesProductsWithOptionsOrMissingSku(): void
    {
        $authorization = $this->createMock(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturn(true);
        $withOptions = $this->product(7, 'simple', 'SKU');
        $withOptions->setData('has_options', 1);
        $missingSku = $this->product(8, 'virtual', '');
        foreach ([$withOptions, $missingSku] as $product) {
            $registry = $this->createMock(Registry::class);
            $registry->method('registry')->with('current_product')->willReturn($product);
            $url = $this->createMock(UrlInterface::class);
            $url->expects(self::never())->method('getUrl');
            self::assertSame([], (new ProductPrices($registry, $authorization, $url, new Eligibility()))->getButtonData());
        }
    }

    #[DataProvider('types')]
    public function testPreservesExactSpecialCharacterSkuInEncodedLink(string $type): void
    {
        $sku = "A/B + & ' \" <é> %";
        $authorization = $this->createMock(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturn(true);
        $registry = $this->createMock(Registry::class);
        $registry->method('registry')->with('current_product')->willReturn($this->product(7, $type, $sku));
        $url = $this->createMock(UrlInterface::class);
        $url->expects(self::once())->method('getUrl')
            ->with('customerpricing/agreement/index', ['_query' => ['sku' => $sku]])
            ->willReturnCallback(static fn ($route, $params) => 'https://example.test/admin/?' .
                http_build_query($params['_query']));
        $button = (new ProductPrices($registry, $authorization, $url, new Eligibility()))->getButtonData();
        self::assertSame('Customer Prices', (string)$button['label']);
        $destination = json_decode(substr($button['on_click'], strlen('location.href = '), -1), true, 512, JSON_THROW_ON_ERROR);
        parse_str((string)parse_url($destination, PHP_URL_QUERY), $query);
        self::assertSame(['sku' => $sku], $query);
        self::assertStringNotContainsString("'", $button['on_click']);
        self::assertStringNotContainsString('<', $button['on_click']);
    }

    public static function types(): array
    {
        return [['simple'], ['virtual']];
    }
}
