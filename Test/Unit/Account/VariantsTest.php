<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Account;

use KramKit\CustomerSpecificPricing\Block\Account\Variants as VariantsView;
use KramKit\CustomerSpecificPricing\Controller\Account\Variants;
use KramKit\CustomerSpecificPricing\Model\Config;
use KramKit\CustomerSpecificPricing\Model\PriceBook\Variants as VariantBook;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Request\Http as Request;
use Magento\Framework\App\Response\Http as Response;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NotFoundException;
use Magento\Framework\View\LayoutInterface;
use Magento\Framework\View\Page\Config as PageConfig;
use Magento\Framework\View\Page\Title;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VariantsTest extends TestCase
{
    public function testDisabledStoreDoesNotAuthenticateOrSearch(): void
    {
        $session = $this->createMock(Session::class);
        $session->expects(self::never())->method('authenticate');
        $book = $this->createMock(VariantBook::class);
        $book->expects(self::never())->method('page');

        $this->expectException(NotFoundException::class);
        $this->action($session, $book, enabled: false)->execute();
    }

    public function testGuestReceivesPrivateMagentoSignInRedirectWithoutSearch(): void
    {
        $session = $this->createMock(Session::class);
        $session->expects(self::once())->method('authenticate')->willReturn(false);
        $session->expects(self::never())->method('getCustomerId');
        $book = $this->createMock(VariantBook::class);
        $book->expects(self::never())->method('page');
        $response = $this->createMock(Response::class);
        $this->expectPrivateHeaders($response);

        self::assertSame($response, $this->action($session, $book, ['parent_sku' => 'EXAMPLE'], response: $response)->execute());
    }

    #[DataProvider('variantFilters')]
    public function testUsesOnlyAuthenticatedCustomerAndExactSkuAndQueryValues(string $variantSku): void
    {
        $sku = ' Café/A+B ';
        $result = ['items' => [], 'quantity' => '2.5', 'next_after' => null];
        $book = $this->createMock(VariantBook::class);
        $book->expects(self::once())->method('page')->with(14, $sku, '2.5000', 4294967295, $variantSku)->willReturn($result);
        $view = $this->createMock(VariantsView::class);
        $view->expects(self::once())->method('setBook')->with($result, $sku, 4294967295);
        $view->expects(self::once())->method('setVariantSku')->with($variantSku);
        $page = $this->page($view);
        $this->expectPrivateHeaders($page);
        $action = $this->action($this->signedIn(), $book, [
            'parent_sku' => $sku, 'variant_sku' => $variantSku, 'qty' => '2.5000', 'after' => '4294967295', 'customer_id' => '99',
        ], $page);

        self::assertInstanceOf(HttpGetActionInterface::class, $action);
        self::assertSame($page, $action->execute());
    }

    public static function variantFilters(): iterable
    {
        yield 'empty filter' => [''];
        yield 'exact Unicode filter with surrounding spaces' => [' BŁue  / Small '];
        yield 'numeric SKU' => ['0'];
    }

    public function testInitialPageDoesNotSearchWithoutParentSku(): void
    {
        $book = $this->createMock(VariantBook::class);
        $book->expects(self::never())->method('page');
        $view = $this->createMock(VariantsView::class);
        $view->expects(self::never())->method('setBook');
        $view->expects(self::never())->method('setQueryError');
        $page = $this->page($view);
        $this->expectPrivateHeaders($page);
        $page->expects(self::never())->method('setHttpResponseCode');

        self::assertSame($page, $this->action($this->signedIn(), $book, page: $page)->execute());
    }

    #[DataProvider('invalidQueries')]
    public function testMalformedQueryStopsBeforeVariantLookup(array $query): void
    {
        $book = $this->createMock(VariantBook::class);
        $book->expects(self::never())->method('page');
        $view = $this->createMock(VariantsView::class);
        $view->expects(self::never())->method('setBook');
        $view->expects(self::once())->method('setQueryError');
        $page = $this->page($view);
        $page->expects(self::once())->method('setHttpResponseCode')->with(400)->willReturnSelf();

        self::assertSame($page, $this->action($this->signedIn(), $book, $query, $page)->execute());
    }

    public static function invalidQueries(): iterable
    {
        yield 'parent array' => [['parent_sku' => ['EXAMPLE']]];
        yield 'variant array' => [['parent_sku' => 'EXAMPLE', 'variant_sku' => ['BLUE']]];
        yield 'quantity array' => [['parent_sku' => 'EXAMPLE', 'qty' => ['1']]];
        yield 'cursor array' => [['parent_sku' => 'EXAMPLE', 'after' => ['1']]];
        yield 'negative cursor' => [['parent_sku' => 'EXAMPLE', 'after' => '-1']];
        yield 'overflowing cursor' => [['parent_sku' => 'EXAMPLE', 'after' => '4294967296']];
    }

    public function testLocalizedModelRejectionProducesGenericPrivateError(): void
    {
        $book = $this->createMock(VariantBook::class);
        $book->expects(self::once())->method('page')->with(14, 'EXAMPLE', '0', 0)
            ->willThrowException(new LocalizedException(__('Enter a positive quantity.')));
        $view = $this->createMock(VariantsView::class);
        $view->expects(self::never())->method('setBook');
        $view->expects(self::once())->method('setQueryError');
        $page = $this->page($view);
        $this->expectPrivateHeaders($page);
        $page->expects(self::once())->method('setHttpResponseCode')->with(400)->willReturnSelf();

        self::assertSame($page, $this->action($this->signedIn(), $book, ['parent_sku' => 'EXAMPLE', 'qty' => '0'], $page)->execute());
    }

    private function action(
        Session $session,
        VariantBook $book,
        array $query = [],
        ?Page $page = null,
        ?Response $response = null,
        bool $enabled = true
    ): Variants {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(3);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $config = $this->createMock(Config::class);
        $config->expects(self::once())->method('isQuickOrderEnabled')->with(3)->willReturn($enabled);
        $request = $this->createStub(Request::class);
        $request->method('getQueryValue')->willReturnCallback(static fn (string $key, string $default) => $query[$key] ?? $default);
        $pages = $this->createMock(PageFactory::class);
        $pages->expects($page === null ? self::never() : self::once())->method('create')->willReturn($page);
        return new Variants($config, $stores, $session, $request, $response ?? $this->createStub(Response::class), $pages, $book);
    }

    private function signedIn(): Session
    {
        $session = $this->createStub(Session::class);
        $session->method('authenticate')->willReturn(true);
        $session->method('getCustomerId')->willReturn(14);
        return $session;
    }

    private function page(VariantsView $view): Page
    {
        $title = $this->createMock(Title::class);
        $title->expects(self::once())->method('set')->willReturnCallback(static function ($value): void {
            self::assertSame('Find variants', (string)$value);
        });
        $config = $this->createStub(PageConfig::class);
        $config->method('getTitle')->willReturn($title);
        $layout = $this->createMock(LayoutInterface::class);
        $layout->expects(self::once())->method('getBlock')->with('kramkit.customer.variants')->willReturn($view);
        $page = $this->createMock(Page::class);
        $page->method('getConfig')->willReturn($config);
        $page->method('getLayout')->willReturn($layout);
        return $page;
    }

    private function expectPrivateHeaders(Page|Response $result): void
    {
        $headers = [
            ['Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0', true],
            ['Pragma', 'no-cache', true],
            ['Referrer-Policy', 'no-referrer', true],
            ['X-Robots-Tag', 'noindex, nofollow', true],
        ];
        $result->expects(self::exactly(count($headers)))->method('setHeader')->willReturnCallback(
            static function (...$arguments) use (&$headers, $result) {
                self::assertSame(array_shift($headers), $arguments);
                return $result;
            }
        );
    }
}
