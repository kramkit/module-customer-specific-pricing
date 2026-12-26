<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Adminhtml;

use KramKit\CustomerSpecificPricing\Block\Adminhtml\Workbench;
use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Agreement\Create;
use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Agreement\Explain;
use KramKit\CustomerSpecificPricing\Model\Agreement\InputValidator;
use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use KramKit\CustomerSpecificPricing\Model\Pricing\Calculator;
use Magento\Backend\Model\Session;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\App\Request\Http;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Session\Storage;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class WorkbenchTest extends TestCase
{
    public function testPaginationFetchesOneExtraPreservesExactSkuAndCachesRows(): void
    {
        $block = $this->blockWithRequest(['sku' => ' SKU-Ü ', 'page' => '2']);
        $manager = $this->createMock(AgreementManager::class);
        $manager->expects(self::once())->method('search')->with(['sku' => ' SKU-Ü '], 26, 25)
            ->willReturn(array_map(static fn (int $id): array => ['agreement_id' => $id], range(1, 26)));
        $this->setProperty($block, 'agreementManager', $manager);
        self::assertCount(25, $block->getRows());
        self::assertTrue($block->hasNextPage());
        self::assertCount(25, $block->getRows());
    }

    public function testInvalidIdFilterDoesNotBroadenSearch(): void
    {
        $block = $this->blockWithRequest(['customer_id' => '-1']);
        $manager = $this->createMock(AgreementManager::class);
        $manager->expects(self::never())->method('search');
        $this->setProperty($block, 'agreementManager', $manager);
        self::assertTrue($block->hasInvalidFilters());
        self::assertSame([], $block->getRows());
    }

    public function testExpiryAndExactSkuAreRetainedForEachPage(): void
    {
        $parameters = ['sku' => ' SKU-Ü/2 ', 'expires_within' => '30', 'limit' => '50', 'page' => '2'];
        $block = $this->getMockBuilder(Workbench::class)->disableOriginalConstructor()->onlyMethods(['getUrl'])->getMock();
        $this->setRequest($block, $parameters);
        $block->expects(self::once())->method('getUrl')->with('*/*/index', ['_query' => [
            'sku' => ' SKU-Ü/2 ', 'expires_within' => '30', 'page' => 3, 'limit' => 50
        ]])->willReturn('/next');
        $manager = $this->createMock(AgreementManager::class);
        $manager->expects(self::once())->method('search')->with([
            'sku' => ' SKU-Ü/2 ', 'expires_within' => '30'
        ], 51, 50)->willReturn([]);
        $this->setProperty($block, 'agreementManager', $manager);
        self::assertFalse($block->hasInvalidFilters());
        self::assertSame([], $block->getRows());
        self::assertSame('/next', $block->getPageUrl(3));
    }

    public function testInvalidExpiryFilterDoesNotBroadenSearch(): void
    {
        $block = $this->blockWithRequest(['expires_within' => '365']);
        $manager = $this->createMock(AgreementManager::class);
        $manager->expects(self::never())->method('search');
        $this->setProperty($block, 'agreementManager', $manager);
        self::assertTrue($block->hasInvalidFilters());
        self::assertSame([], $block->getRows());
    }

    public function testStatusAndOwnershipFollowPaginationAndAgreementActions(): void
    {
        $filters = ['agreement_status' => 'scheduled', 'agreement_ownership' => 'manual'];
        $block = $this->getMockBuilder(Workbench::class)->disableOriginalConstructor()->onlyMethods(['getUrl'])->getMock();
        $this->setRequest($block, $filters + ['page' => '2', 'limit' => '50', 'status' => 'pending']);
        $block->expects(self::exactly(4))->method('getUrl')->willReturnCallback(static function (
            string $route,
            array $params
        ): string {
            self::assertSame('*/*/index', $route);
            return http_build_query($params);
        });
        $manager = $this->createMock(AgreementManager::class);
        $timestamp = 1772366400;
        $this->setProperty($block, 'currentTimestamp', $timestamp);
        $manager->expects(self::once())->method('search')->with($filters, 51, 50, $timestamp)->willReturn([]);
        $this->setProperty($block, 'agreementManager', $manager);

        self::assertSame([], $block->getRows());
        foreach ([
            [null, ['replace_id' => 14], 2],
            [null, ['renew_id' => 15], 2],
            [null, [], 2],
            [3, [], 3]
        ] as [$page, $action, $expectedPage]) {
            parse_str($block->getPageUrl($page, $action), $params);
            self::assertEquals($action + ['_query' => $filters + ['page' => $expectedPage, 'limit' => 50]], $params);
        }
    }

    public function testExpiryStatusOptionUsesExistingExpiryQuery(): void
    {
        $block = $this->blockWithRequest(['agreement_status' => 'expires_7', 'agreement_ownership' => 'external']);
        $manager = $this->createMock(AgreementManager::class);
        $manager->expects(self::once())->method('search')->with([
            'agreement_ownership' => 'external', 'expires_within' => '7'
        ], 26, 0)->willReturn([]);
        $this->setProperty($block, 'agreementManager', $manager);

        self::assertFalse($block->hasInvalidFilters());
        self::assertSame([], $block->getRows());
    }

    #[DataProvider('invalidStatusAndOwnershipFilters')]
    public function testInvalidStatusAndOwnershipFiltersDoNotBroadenSearch(array $parameters): void
    {
        $block = $this->blockWithRequest($parameters);
        $manager = $this->createMock(AgreementManager::class);
        $manager->expects(self::never())->method('search');
        $this->setProperty($block, 'agreementManager', $manager);

        self::assertTrue($block->hasInvalidFilters());
        self::assertSame([], $block->getRows());
    }

    public static function invalidStatusAndOwnershipFilters(): array
    {
        return [
            'unknown status' => [['agreement_status' => 'pending']],
            'array status' => [['agreement_status' => ['current']]],
            'unknown ownership' => [['agreement_ownership' => 'owner']],
            'array ownership' => [['agreement_ownership' => ['manual']]],
            'incompatible status and expiry' => [['agreement_status' => 'revoked', 'expires_within' => '30']],
            'different expiry windows' => [['agreement_status' => 'expires_7', 'expires_within' => '30']]
        ];
    }

    public function testSimulationIsConsumedFromSessionOnce(): void
    {
        $block = $this->blockWithRequest([]);
        $session = (new \ReflectionClass(Session::class))->newInstanceWithoutConstructor();
        $result = ['input' => ['sku' => ' SKU-Ü '], 'result' => ['price' => 5]];
        $this->setProperty($session, 'storage', new Storage('default', [Explain::RESULT_KEY => $result]));
        $this->setProperty($block, '_backendSession', $session);
        self::assertSame($result, $block->getSimulation());
        self::assertNull($session->getData(Explain::RESULT_KEY));
        self::assertSame($result, $block->getSimulation());
    }

    public function testViewOnlyRoleCannotPrefillReplacement(): void
    {
        $block = $this->blockWithRequest(['replace_id' => '12']);
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturn(false);
        $this->setProperty($block, '_authorization', $authorization);
        $manager = $this->createMock(AgreementManager::class);
        $manager->expects(self::never())->method('search');
        $this->setProperty($block, 'agreementManager', $manager);
        self::assertNull($block->getReplacementAgreement());
    }

    public function testExpiredAgreementCannotBePrefilledForReplacement(): void
    {
        $block = $this->blockWithRequest(['replace_id' => '12']);
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturn(true);
        $this->setProperty($block, '_authorization', $authorization);
        $manager = $this->createMock(AgreementManager::class);
        $manager->expects(self::once())->method('search')->with(['agreement_id' => 12], 1)
            ->willReturn([['agreement_id' => 12, 'ends_at' => '2000-01-01 00:00:00']]);
        $this->setProperty($block, 'agreementManager', $manager);
        self::assertNull($block->getReplacementAgreement());
    }

    public function testViewOnlyRoleCannotPrefillRenewal(): void
    {
        $block = $this->blockWithRequest(['renew_id' => '12']);
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturn(false);
        $this->setProperty($block, '_authorization', $authorization);
        $manager = $this->createMock(AgreementManager::class);
        $manager->expects(self::never())->method('search');
        $this->setProperty($block, 'agreementManager', $manager);
        self::assertNull($block->getRenewalAgreement());
    }

    public function testCreateUsesExactSkuAndCustomerFromWorkbenchFilters(): void
    {
        $block = $this->blockWithRequest(['sku' => ' SKU-Ü ', 'customer_id' => '17']);
        $session = (new \ReflectionClass(Session::class))->newInstanceWithoutConstructor();
        $this->setProperty($session, 'storage', new Storage());
        $this->setProperty($block, '_backendSession', $session);
        $this->setProperty($block, 'agreementValidator', new InputValidator());
        self::assertSame(' SKU-Ü ', $block->getFormValue('sku'));
        self::assertSame('17', $block->getFormValue('customer_id'));
    }

    public function testSubmittedCreateFormTakesPrecedenceOverFilters(): void
    {
        $block = $this->blockWithRequest(['sku' => 'Filter-Ü', 'customer_id' => '17']);
        $session = (new \ReflectionClass(Session::class))->newInstanceWithoutConstructor();
        $data = [Create::FORM_DATA_KEY => ['sku' => ' Submitted-Ü ', 'customer_id' => '']];
        $this->setProperty($session, 'storage', new Storage('default', $data));
        $this->setProperty($block, '_backendSession', $session);
        self::assertSame(' Submitted-Ü ', $block->getFormValue('sku'));
        self::assertSame('', $block->getFormValue('customer_id'));
    }

    public function testRenewalEstimateComparesFixedAndPercentAtWebsiteRegularPrice(): void
    {
        $block = $this->blockWithRequest([]);
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(3);
        $store->method('getName')->willReturn('European Store');
        $website = $this->createStub(Website::class);
        $website->method('getDefaultStore')->willReturn($store);
        $website->method('getBaseCurrencyCode')->willReturn('EUR');
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getWebsite')->willReturn($website);
        $this->setProperty($block, '_storeManager', $stores);
        $product = $this->createStub(Product::class);
        $product->method('getSku')->willReturn('Child-Ü');
        $product->method('getPrice')->willReturn(20.0);
        $product->method('getWebsiteIds')->willReturn([2]);
        $products = $this->createMock(ProductRepositoryInterface::class);
        $products->expects(self::once())->method('getById')->with(9, false, 3)->willReturn($product);
        $this->setProperty($block, 'products', $products);
        $this->setProperty($block, 'calculator', new Calculator());
        $previous = [
            'agreement_id' => 12, 'website_id' => 2, 'product_id' => 9, 'sku' => 'Child-Ü',
            'currency_code' => 'EUR', 'min_qty' => '1.0000', 'price_type' => 'fixed', 'price_value' => '18.5000'
        ];
        $successor = ['min_qty' => '1.0000', 'price_type' => 'percent', 'price_value' => '10.0000'];
        self::assertSame([
            'regular' => '20', 'before' => '18.5', 'after' => '18', 'difference' => '-0.5', 'store' => 'European Store'
        ], $block->getRenewalPriceEstimate($previous, $successor));
    }

    private function blockWithRequest(array $parameters): Workbench
    {
        $block = (new \ReflectionClass(Workbench::class))->newInstanceWithoutConstructor();
        $this->setRequest($block, $parameters);
        return $block;
    }

    private function setRequest(Workbench $block, array $parameters): void
    {
        $request = $this->createStub(Http::class);
        $request->method('getParam')->willReturnCallback(static fn ($key, $default = null) => $parameters[$key] ?? $default);
        $this->setProperty($block, '_request', $request);
    }

    private function setProperty(object $object, string $name, mixed $value): void
    {
        $owner = $object instanceof Workbench ? Workbench::class : $object;
        (new \ReflectionProperty($owner, $name))->setValue($object, $value);
    }
}
