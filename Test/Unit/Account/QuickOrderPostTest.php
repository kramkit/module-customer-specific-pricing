<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Account;

use KramKit\CustomerSpecificPricing\Block\Account\MyPrices;
use KramKit\CustomerSpecificPricing\Controller\Account\Confirm;
use KramKit\CustomerSpecificPricing\Controller\Account\Review;
use KramKit\CustomerSpecificPricing\Model\Config;
use KramKit\CustomerSpecificPricing\Model\QuickOrder\Order;
use KramKit\CustomerSpecificPricing\Model\QuickOrder\Sheet;
use KramKit\CustomerSpecificPricing\Model\QuickOrder\Submission;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\AbstractResult;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\View\LayoutInterface;
use Magento\Framework\View\Page\Config as PageConfig;
use Magento\Framework\View\Page\Title;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QuickOrderPostTest extends TestCase
{
    private const KEY = 'SessionFormKey01';
    private const CUSTOMER = 42;
    private const STORE = 3;

    #[DataProvider('blockedRequests')]
    public function testRejectedRequestsNeverReviewOrConfirm(
        string $action,
        bool $post,
        mixed $key,
        bool $enabled,
        bool $signedIn,
        int $customerId,
        int $status
    ): void {
        $raw = $this->getMockBuilder(Raw::class)->onlyMethods(['setHttpResponseCode', 'setHeader'])->getMock();
        $raw->expects(self::once())->method('setHttpResponseCode')->with($status)->willReturnSelf();
        $extraHeaders = ['Content-Type' => 'text/plain; charset=UTF-8'];
        if ($status === 405) {
            $extraHeaders['Allow'] = 'POST';
        }
        $this->expectPrivateHeaders($raw, $extraHeaders);
        $raws = $this->createStub(RawFactory::class);
        $raws->method('create')->willReturn($raw);
        $order = $this->createMock(Order::class);
        $order->expects(self::never())->method('review');
        $order->expects(self::never())->method('confirm');
        $request = $this->request(['form_key' => $key, 'sheet' => 'SKU,1', 'token' => str_repeat('a', 64)], $post);
        $session = $this->session($signedIn, $customerId);
        $controller = $action === Review::class
            ? new Review(
                $request, $this->config($enabled), $this->stores(), $session, $this->submission(), new Sheet(),
                $order, $raws, $this->createStub(PageFactory::class)
            )
            : new Confirm(
                $request, $this->config($enabled), $this->stores(), $session, $this->submission(), $order,
                $raws, $this->createStub(RedirectFactory::class), $this->createStub(ManagerInterface::class)
            );
        self::assertSame($status !== 403, $controller->validateForCsrf($request));
        self::assertSame($raw, $controller->execute());
    }

    public static function blockedRequests(): iterable
    {
        foreach ([Review::class, Confirm::class] as $action) {
            yield "$action GET" => [$action, false, self::KEY, true, true, self::CUSTOMER, 405];
            yield "$action wrong key" => [$action, true, 'Wrong', true, true, self::CUSTOMER, 403];
            yield "$action array key" => [$action, true, [self::KEY], true, true, self::CUSTOMER, 403];
            yield "$action disabled" => [$action, true, self::KEY, false, true, self::CUSTOMER, 404];
            yield "$action guest" => [$action, true, self::KEY, true, false, self::CUSTOMER, 401];
            yield "$action missing customer" => [$action, true, self::KEY, true, true, 0, 401];
        }
    }

    public function testReviewUsesCurrentCustomerAndPassesReviewedDataToPrivateView(): void
    {
        $sheet = "sku,qty\n\"SKU, A\",2.125\n";
        $lines = (new Sheet())->parse($sheet);
        $review = ['lines' => $lines];
        $token = str_repeat('a', 64);
        $order = $this->createMock(Order::class);
        $order->expects(self::once())->method('review')->with(self::CUSTOMER, $lines)->willReturn([
            'review' => $review,
            'token' => $token,
        ]);
        $order->expects(self::never())->method('confirm');
        $view = $this->createMock(MyPrices::class);
        $view->expects(self::once())->method('setReview')->with($review, $sheet, $token, '');
        $page = $this->page($view);
        $page->expects(self::never())->method('setHttpResponseCode');

        self::assertSame($page, $this->review($order, $page, $sheet)->execute());
    }

    #[DataProvider('malformedSheets')]
    public function testMalformedSheetReturnsSafeEditableValidationPage(string $sheet, string $retained): void
    {
        $order = $this->createMock(Order::class);
        $order->expects(self::never())->method('review');
        $view = $this->createMock(MyPrices::class);
        $view->expects(self::once())->method('setReview')->with(
            [], $retained, '', self::logicalNot(self::equalTo(''))
        );
        $page = $this->page($view);
        $page->expects(self::once())->method('setHttpResponseCode')->with(400)->willReturnSelf();
        self::assertSame($page, $this->review($order, $page, $sheet)->execute());
    }

    public static function malformedSheets(): iterable
    {
        yield 'valid UTF-8 with invalid quantity' => ["Café,broken\n", "Café,broken\n"];
        yield 'invalid UTF-8' => ["SKU\xFF,1\n", ''];
        yield 'oversized' => [str_repeat('a', Sheet::MAX_BYTES + 1), ''];
    }

    public function testOrderReviewFailureReturnsGenericPage(): void
    {
        $sheet = "SKU,1\n";
        $order = $this->createMock(Order::class);
        $order->expects(self::once())->method('review')->willThrowException(new \RuntimeException('Internal error'));
        $view = $this->createMock(MyPrices::class);
        $view->expects(self::once())->method('setReview')->with(
            [], $sheet, '', 'Unable to review your quick order. Please try again later.'
        );
        $page = $this->page($view);
        $page->expects(self::once())->method('setHttpResponseCode')->with(500)->willReturnSelf();
        self::assertSame($page, $this->review($order, $page, $sheet)->execute());
    }

    #[DataProvider('confirmationResults')]
    public function testConfirmationUsesOnlySessionBuyerAndValidToken(mixed $token, bool $fails, bool $succeeds): void
    {
        $order = $this->createMock(Order::class);
        $order->expects(self::never())->method('review');
        if ($fails) {
            $order->expects(self::once())->method('confirm')->with(self::CUSTOMER, $token)
                ->willThrowException(new \RuntimeException('Internal error'));
        } elseif ($succeeds) {
            $order->expects(self::once())->method('confirm')->with(self::CUSTOMER, $token);
        } else {
            $order->expects(self::never())->method('confirm');
        }

        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($succeeds ? self::once() : self::never())->method('addSuccessMessage')->with(
            self::callback(static fn ($message): bool => (string)$message === 'Your quick order items were added to your cart.')
        );
        $messages->expects($succeeds ? self::never() : self::once())->method('addErrorMessage')->with(
            self::callback(static fn ($message): bool =>
                (string)$message === 'Prices, quantities, stock or your cart may have changed. Review your quick order again.')
        );

        $redirect = $this->createMock(Redirect::class);
        $redirect->expects(self::once())->method('setHttpResponseCode')->with(303)->willReturnSelf();
        $redirect->expects(self::once())->method('setPath')
            ->with($succeeds ? 'checkout/cart/index' : 'kramkitpricing/account/index')->willReturnSelf();
        $this->expectPrivateHeaders($redirect);
        $redirects = $this->createStub(RedirectFactory::class);
        $redirects->method('create')->willReturn($redirect);

        $action = new Confirm(
            $this->request(['form_key' => self::KEY, 'token' => $token, 'customer_id' => '999', 'sku' => 'OTHER']),
            $this->config(true), $this->stores(), $this->session(), $this->submission(), $order,
            $this->createStub(RawFactory::class), $redirects, $messages
        );
        self::assertSame($redirect, $action->execute());
    }

    public static function confirmationResults(): iterable
    {
        yield 'valid' => [str_repeat('b', 64), false, true];
        yield 'order error' => [str_repeat('c', 64), true, false];
        yield 'array token' => [[str_repeat('d', 64)], false, false];
        yield 'missing token' => [null, false, false];
    }

    private function review(Order $order, Page $page, string $sheet): Review
    {
        $pages = $this->createStub(PageFactory::class);
        $pages->method('create')->willReturn($page);
        return new Review(
            $this->request(['form_key' => self::KEY, 'sheet' => $sheet, 'customer_id' => '999']),
            $this->config(true), $this->stores(), $this->session(), $this->submission(), new Sheet(),
            $order, $this->createStub(RawFactory::class), $pages
        );
    }

    private function page(MyPrices $view): Page
    {
        $layout = $this->createMock(LayoutInterface::class);
        $layout->expects(self::once())->method('getBlock')->with('kramkit.customer.quick.order')->willReturn($view);
        $title = $this->createStub(Title::class);
        $config = $this->createStub(PageConfig::class);
        $config->method('getTitle')->willReturn($title);
        $page = $this->createMock(Page::class);
        $page->method('getConfig')->willReturn($config);
        $page->method('getLayout')->willReturn($layout);
        $this->expectPrivateHeaders($page);
        return $page;
    }

    private function config(bool $enabled): Config
    {
        $config = $this->createStub(Config::class);
        $config->method('isQuickOrderEnabled')->willReturnMap([[self::STORE, $enabled]]);
        return $config;
    }

    private function stores(): StoreManagerInterface
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(self::STORE);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        return $stores;
    }

    private function session(bool $signedIn = true, int $customerId = self::CUSTOMER): Session
    {
        $session = $this->createStub(Session::class);
        $session->method('isLoggedIn')->willReturn($signedIn);
        $session->method('getCustomerId')->willReturn($customerId);
        return $session;
    }

    private function submission(): Submission
    {
        $key = $this->createStub(FormKey::class);
        $key->method('getFormKey')->willReturn(self::KEY);
        return new Submission($key);
    }

    private function request(array $post, bool $isPost = true): Http
    {
        $request = $this->createStub(Http::class);
        $request->method('isPost')->willReturn($isPost);
        $request->method('getPostValue')->willReturnCallback(static fn ($name) => $post[$name] ?? null);
        return $request;
    }

    private function expectPrivateHeaders(AbstractResult $result, array $extra = []): void
    {
        $headers = [
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
            'X-Content-Type-Options' => 'nosniff',
        ] + $extra;
        $result->expects(self::exactly(count($headers)))->method('setHeader')->willReturnCallback(
            static function (string $name, string $value, bool $replace) use ($result, &$headers): AbstractResult {
                self::assertArrayHasKey($name, $headers);
                self::assertSame($headers[$name], $value);
                self::assertTrue($replace);
                unset($headers[$name]);
                return $result;
            }
        );
    }
}
