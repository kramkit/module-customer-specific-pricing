<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Account;

use KramKit\CustomerSpecificPricing\Block\Account\MyPrices;
use KramKit\CustomerSpecificPricing\Controller\Account\Index;
use KramKit\CustomerSpecificPricing\Model\Config;
use KramKit\CustomerSpecificPricing\Model\PriceBook\Book;
use KramKit\CustomerSpecificPricing\Model\QuickOrder\Retry;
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

final class IndexTest extends TestCase
{
    public function testDisabledStoreHasNoRouteContentOrPriceLookup(): void
    {
        $session = $this->createMock(Session::class);
        $session->expects(self::never())->method('authenticate');
        $pages = $this->createMock(PageFactory::class);
        $pages->expects(self::never())->method('create');
        $book = $this->createMock(Book::class);
        $book->expects(self::never())->method('page');
        $action = $this->action($session, $pages, $book, enabled: false);

        $this->expectException(NotFoundException::class);
        $action->execute();
    }

    public function testGuestUsesMagentoSignInWithoutLookingUpPrices(): void
    {
        $session = $this->createMock(Session::class);
        $session->expects(self::once())->method('authenticate')->willReturn(false);
        $session->expects(self::never())->method('getCustomerId');
        $pages = $this->createMock(PageFactory::class);
        $pages->expects(self::never())->method('create');
        $book = $this->createMock(Book::class);
        $book->expects(self::never())->method('page');
        $response = $this->createMock(Response::class);
        $this->expectPrivateHeaders($response);

        self::assertSame($response, $this->action($session, $pages, $book, response: $response, quickOrder: true)->execute());
    }

    #[DataProvider('queries')]
    public function testUsesSessionBuyerAndPreservesQueryValues(array $query, string $qty, string $sku, int $after): void
    {
        $view = $this->createMock(MyPrices::class);
        $rows = ['items' => [], 'quantity' => $qty, 'next_after' => null, 'currency' => 'EUR', 'includes_tax' => true];
        $view->expects(self::once())->method('setBook')->with($rows, $sku, $after);
        $view->expects(self::never())->method('setQueryError');
        $view->expects(self::never())->method('setRetrySheet');
        $book = $this->createMock(Book::class);
        $book->expects(self::once())->method('page')->with(14, $qty, $sku, $after, 20)->willReturn($rows);
        $page = $this->page($view);
        $page->expects(self::never())->method('setHttpResponseCode');
        $this->expectPrivateHeaders($page);
        $action = $this->action($this->signedInSession(), $this->pages($page), $book, $query);

        self::assertInstanceOf(HttpGetActionInterface::class, $action);
        self::assertSame($page, $action->execute());
    }

    public static function queries(): iterable
    {
        yield 'defaults' => [[], '1', '', 0];
        yield 'exact Unicode SKU with surrounding spaces' => [
            ['qty' => '2.125', 'sku' => ' Café/A+B ', 'after' => '4294967295', 'customer_id' => '99'],
            '2.125', ' Café/A+B ', 4294967295,
        ];
    }

    #[DataProvider('malformedQueries')]
    public function testRejectsMalformedRequestBeforeBookLookup(array $query): void
    {
        $view = $this->createMock(MyPrices::class);
        $view->expects(self::once())->method('setQueryError');
        $view->expects(self::never())->method('setBook');
        $book = $this->createMock(Book::class);
        $book->expects(self::never())->method('page');
        $page = $this->page($view);
        $page->expects(self::once())->method('setHttpResponseCode')->with(400);

        self::assertSame($page, $this->action($this->signedInSession(), $this->pages($page), $book, $query)->execute());
    }

    public static function malformedQueries(): iterable
    {
        yield 'array quantity' => [['qty' => ['1']]];
        yield 'array SKU' => [['sku' => ['EXAMPLE']]];
        yield 'array cursor' => [['after' => ['1']]];
        yield 'negative cursor' => [['after' => '-1']];
        yield 'overflowing cursor' => [['after' => '4294967296']];
        yield 'malformed cursor' => [['after' => '1e2']];
    }

    public function testBookRejectionShowsGenericErrorWithoutPriceData(): void
    {
        $view = $this->createMock(MyPrices::class);
        $view->expects(self::once())->method('setQueryError');
        $view->expects(self::never())->method('setBook');
        $book = $this->createMock(Book::class);
        $book->expects(self::once())->method('page')->with(14, '0')->willThrowException(
            new LocalizedException(__('Enter a positive quantity.'))
        );
        $page = $this->page($view);
        $page->expects(self::once())->method('setHttpResponseCode')->with(400);
        $this->expectPrivateHeaders($page);

        $action = $this->action($this->signedInSession(), $this->pages($page), $book, ['qty' => '0'], quickOrder: true);
        self::assertSame($page, $action->execute());
    }

    public function testRecoveryUsesOnlyTheAuthenticatedBuyerAndActiveStore(): void
    {
        $sheet = "\" café,A \",\"2.25\"\n";
        $retry = $this->createMock(Retry::class);
        $retry->expects(self::once())->method('take')->with(14, 3)->willReturn($sheet);
        $view = $this->createMock(MyPrices::class);
        $view->expects(self::once())->method('setRetrySheet')->with($sheet);
        $page = $this->page($view);
        $this->expectPrivateHeaders($page);
        $action = $this->action(
            $this->signedInSession(),
            $this->pages($page),
            $this->createStub(Book::class),
            ['customer_id' => '99', 'store' => '4'],
            quickOrder: true,
            retry: $retry
        );

        self::assertSame($page, $action->execute());
    }

    private function action(
        Session $session,
        PageFactory $pages,
        Book $book,
        array $query = [],
        bool $enabled = true,
        ?Response $response = null,
        bool $quickOrder = false,
        ?Retry $retry = null
    ): Index {
        $config = $this->createMock(Config::class);
        $config->expects(self::once())->method('isPriceBookEnabled')->with(3)->willReturn($enabled);
        $config->method('isQuickOrderEnabled')->with(3)->willReturn($quickOrder);
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(3);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $request = $this->createStub(Request::class);
        $request->method('getQueryValue')->willReturnCallback(static fn (string $key, string $default) => $query[$key] ?? $default);
        if ($retry === null) {
            $retry = $this->createMock(Retry::class);
            $retry->expects(self::never())->method('take');
        }
        return new Index($config, $stores, $session, $request, $response ?? $this->createStub(Response::class), $pages, $book, $retry);
    }

    private function signedInSession(): Session
    {
        $session = $this->createStub(Session::class);
        $session->method('authenticate')->willReturn(true);
        $session->method('getCustomerId')->willReturn(14);
        return $session;
    }

    private function page(MyPrices $view): Page
    {
        $layout = $this->createMock(LayoutInterface::class);
        $built = false;
        $layout->expects(self::once())->method('getBlock')->with('kramkit.customer.my.prices')
            ->willReturnCallback(static function () use ($view, &$built): MyPrices {
                self::assertTrue($built, 'Resolve theme configuration before retaining the account block.');
                return $view;
            });
        $title = $this->createMock(Title::class);
        $title->expects(self::once())->method('set')->willReturnCallback(static function ($title) {
            self::assertSame('My Prices', (string)$title);
        });
        $config = $this->createStub(PageConfig::class);
        $config->method('getTitle')->willReturnCallback(static function () use ($title, &$built): Title {
            $built = true;
            return $title;
        });
        $page = $this->createMock(Page::class);
        $page->method('getConfig')->willReturn($config);
        $page->method('getLayout')->willReturn($layout);
        return $page;
    }

    private function pages(Page $page): PageFactory
    {
        $pages = $this->createStub(PageFactory::class);
        $pages->method('create')->willReturn($page);
        return $pages;
    }

    private function expectPrivateHeaders(Page|Response $result): void
    {
        $expected = [
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
        ];
        $result->expects(self::exactly(count($expected)))->method('setHeader')->willReturnCallback(
            static function (string $name, string $value, bool $replace) use (&$expected, $result) {
                self::assertArrayHasKey($name, $expected);
                self::assertSame($expected[$name], $value);
                self::assertTrue($replace);
                unset($expected[$name]);
                return $result;
            }
        );
    }
}
