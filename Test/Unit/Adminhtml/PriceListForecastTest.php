<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Adminhtml;

use KramKit\CustomerSpecificPricing\Block\Adminhtml\PriceList;
use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Pricelist\Forecast;
use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Pricelist\Index;
use KramKit\CustomerSpecificPricing\Model\PriceList\Forecast as DemandForecast;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Auth;
use Magento\Backend\Model\View\Result\Page;
use Magento\Backend\Model\View\Result\Redirect;
use Magento\Backend\Model\View\Result\RedirectFactory;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\View\LayoutInterface;
use Magento\Framework\View\Page\Config;
use Magento\Framework\View\Page\Title;
use Magento\Framework\View\Result\PageFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class PriceListForecastTest extends TestCase
{
    private const SNAPSHOT = 'e1f68de271be158eb3091efbb66915d225605b4af04d5f3cb58fc2472666de50';
    private const SAMPLE = "customer_id,sku,qty,occurrences\n7,Éxact,2.0001,3";

    #[DataProvider('permissions')]
    public function testRouteRequiresListsAndPricingPermissions(array $allowed, bool $expected): void
    {
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(
            static fn (string $resource): bool => in_array($resource, $allowed, true)
        );
        $context = $this->createStub(Context::class);
        $context->method('getAuthorization')->willReturn($authorization);
        $action = new Forecast(
            $context,
            $this->createStub(DemandForecast::class),
            $this->createStub(PageFactory::class),
            new NullLogger()
        );

        self::assertInstanceOf(HttpPostActionInterface::class, $action);
        self::assertSame($expected, (new \ReflectionMethod($action, '_isAllowed'))->invoke($action));
    }

    public static function permissions(): iterable
    {
        yield 'lists and agreements' => [[Index::ADMIN_RESOURCE, Forecast::ADMIN_RESOURCE], true];
        yield 'lists and orders' => [[Index::ADMIN_RESOURCE, 'Magento_Sales::sales_order'], false];
        yield 'agreements and orders' => [[Forecast::ADMIN_RESOURCE, 'Magento_Sales::sales_order'], false];
        yield 'orders only' => [['Magento_Sales::sales_order'], false];
    }

    #[DataProvider('invalidRequests')]
    public function testInvalidRequestsNeverRunTheForecast(array $post, array $options, array $return): void
    {
        [$context, $redirect, $messages] = $this->context($post, $options);
        $messages->expects(self::once())->method('addErrorMessage');
        $redirect->expects(self::once())->method('setPath')->with('*/*/index', $return)->willReturnSelf();
        $forecast = $this->createMock(DemandForecast::class);
        $forecast->expects(self::never())->method('run');
        $pages = $this->createMock(PageFactory::class);
        $pages->expects(self::never())->method('create');

        self::assertSame($redirect, (new Forecast($context, $forecast, $pages, new NullLogger()))->execute());
    }

    public static function invalidRequests(): iterable
    {
        $review = ['list_id' => 18];
        yield 'GET' => [[], ['post' => false], []];
        yield 'key only in query' => [['form_key' => null], [], []];
        yield 'query key disagrees with posted key' => [[], ['form_key' => 'other-key'], []];
        yield 'wrong form key' => [[], ['valid_key' => false], []];
        yield 'no signed-in Admin' => [[], ['actor' => false], []];
        yield 'list ID only in query' => [['list_id' => null], [], []];
        yield 'overflowing revision ID' => [['list_id' => '4294967296'], [], []];
        yield 'snapshot only in query' => [['snapshot' => null], [], $review];
        yield 'snapshot must be canonical' => [['snapshot' => strtoupper(self::SNAPSHOT)], [], $review];
        yield 'store only in query' => [['store_id' => null], [], $review];
        yield 'numeric prefix is insufficient' => [['store_id' => '4e1'], [], $review];
        yield 'mode only in query' => [['mode' => null], [], $review];
        yield 'mode is exact' => [['mode' => 'history '], [], $review];
        yield 'order history requires sales access' => [['mode' => 'history'], [], $review];
        yield 'invalid day option' => [['mode' => 'history', 'days' => '07'], ['orders' => true], $review];
        yield 'unsupported day option' => [['mode' => 'history', 'days' => '8'], ['orders' => true], $review];
        yield 'array day option' => [['days' => ['30']], [], $review];
        yield 'CSV only in query' => [['csv' => null], [], $review];
        yield 'array CSV' => [['csv' => ['row']], [], $review];
        yield 'blank CSV' => [['csv' => " \r\n"], [], $review];
        yield 'non-UTF-8 CSV' => [['csv' => self::SAMPLE . "\xFF"], [], $review];
        yield 'character count below limit and byte count over limit' => [['csv' => str_repeat('é', 16385)], [], $review];
    }

    #[DataProvider('validRequests')]
    public function testValidPostRendersSameReviewWithNoStoreAndExactInput(
        array $post,
        bool $orders,
        string $mode,
        int $days,
        string $csv
    ): void {
        [$context, $redirect, $messages] = $this->context($post, ['orders' => $orders]);
        $redirect->expects(self::never())->method('setPath');
        $messages->expects(self::never())->method('addErrorMessage');
        $result = ['mode' => $mode, 'summary' => ['difference' => '12.00006000']];
        $forecast = $this->createMock(DemandForecast::class);
        $forecast->expects(self::once())->method('run')->with(18, self::SNAPSHOT, 4, $mode, $days, $csv)
            ->willReturn($result);

        $block = $this->createMock(PriceList::class);
        $block->expects(self::once())->method('setForecast')->with(
            18,
            self::SNAPSHOT,
            ['store_id' => 4, 'mode' => $mode, 'days' => $days, 'csv' => $csv],
            $result
        );
        $layout = $this->createMock(LayoutInterface::class);
        $layout->expects(self::once())->method('getBlock')->with(PriceList::BLOCK_NAME)->willReturn($block);
        $config = $this->createStub(Config::class);
        $config->method('getTitle')->willReturn($this->createStub(Title::class));
        $page = $this->createMock(Page::class);
        $page->expects(self::once())->method('addHandle')->with(Index::LAYOUT_HANDLE)->willReturnSelf();
        $page->expects(self::once())->method('setActiveMenu')->with(Index::ADMIN_RESOURCE)->willReturnSelf();
        $page->expects(self::once())->method('setHeader')
            ->with('Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0', true)->willReturnSelf();
        $page->method('getLayout')->willReturn($layout);
        $page->method('getConfig')->willReturn($config);
        $pages = $this->createStub(PageFactory::class);
        $pages->method('create')->willReturn($page);

        self::assertSame($page, (new Forecast($context, $forecast, $pages, new NullLogger()))->execute());
    }

    public static function validRequests(): iterable
    {
        yield 'sample only uses posted fields' => [[], false, 'sample', 30, self::SAMPLE];
        yield 'byte limit is inclusive' => [['csv' => str_repeat('é', 16384)], false, 'sample', 30, str_repeat('é', 16384)];
        yield 'history uses no posted CSV' => [['mode' => 'history', 'days' => '7', 'csv' => ['untrusted']], true, 'history', 7, ''];
        yield 'history defaults to 30 days' => [['mode' => 'history'], true, 'history', 30, ''];
        yield 'history explicitly uses 90 days' => [['mode' => 'history', 'days' => '90'], true, 'history', 90, ''];
    }

    public function testInvalidatedReviewRedirectsWithSafeGuidance(): void
    {
        [$context, $redirect, $messages] = $this->context();
        $messages->expects(self::once())->method('addErrorMessage')->with('Refresh the pending revision.');
        $redirect->expects(self::once())->method('setPath')->with('*/*/index', ['list_id' => 18])->willReturnSelf();
        $forecast = $this->createMock(DemandForecast::class);
        $forecast->expects(self::once())->method('run')
            ->willThrowException(new LocalizedException(__('Refresh the pending revision.')));
        $pages = $this->createMock(PageFactory::class);
        $pages->expects(self::never())->method('create');

        self::assertSame($redirect, (new Forecast($context, $forecast, $pages, new NullLogger()))->execute());
    }

    public function testUnexpectedFailureDoesNotExposeSensitiveDetails(): void
    {
        [$context, $redirect, $messages] = $this->context();
        $messages->expects(self::once())->method('addErrorMessage')
            ->with(self::callback(static fn ($message): bool => !str_contains((string) $message, self::SAMPLE)));
        $redirect->expects(self::once())->method('setPath')->with('*/*/index', ['list_id' => 18])->willReturnSelf();
        $error = new \RuntimeException(self::SAMPLE);
        $forecast = $this->createMock(DemandForecast::class);
        $forecast->expects(self::once())->method('run')->willThrowException($error);
        $pages = $this->createMock(PageFactory::class);
        $pages->expects(self::never())->method('create');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('critical')->with($error);

        self::assertSame($redirect, (new Forecast($context, $forecast, $pages, $logger))->execute());
    }

    private function context(array $fields = [], array $options = []): array
    {
        $post = $fields + [
            'form_key' => 'form-key', 'list_id' => '18', 'snapshot' => self::SNAPSHOT,
            'store_id' => '4', 'mode' => 'sample', 'csv' => self::SAMPLE,
        ];
        $params = [
            'form_key' => $options['form_key'] ?? 'form-key', 'list_id' => '99', 'snapshot' => self::SNAPSHOT,
            'store_id' => '9', 'mode' => 'history', 'days' => '90', 'csv' => 'query demand',
        ];
        $request = $this->createStub(Http::class);
        $request->method('isPost')->willReturn($options['post'] ?? true);
        $request->method('getParam')->willReturnCallback(
            static fn (string $field, mixed $default = null): mixed => $params[$field] ?? $default
        );
        $request->method('getPostValue')->willReturnCallback(
            static fn (string $field, mixed $default = null): mixed => $post[$field] ?? $default
        );
        $validatable = ($options['post'] ?? true) && $post['form_key'] === $params['form_key'];
        $validator = $this->createMock(Validator::class);
        $validator->expects($validatable ? self::once() : self::never())
            ->method('validate')->with($request)->willReturn($options['valid_key'] ?? true);
        $auth = $this->createStub(Auth::class);
        $auth->method('getUser')->willReturn(($options['actor'] ?? true) ? new DataObject(['id' => 2]) : null);
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(
            static fn (string $resource): bool => $resource !== 'Magento_Sales::sales_order' || ($options['orders'] ?? false)
        );
        $messages = $this->createMock(ManagerInterface::class);
        $redirect = $this->createMock(Redirect::class);
        $redirectFactory = $this->createStub(RedirectFactory::class);
        $redirectFactory->method('create')->willReturn($redirect);
        $context = $this->createStub(Context::class);
        foreach ([
            'getRequest' => $request, 'getFormKeyValidator' => $validator, 'getAuth' => $auth,
            'getMessageManager' => $messages, 'getResultRedirectFactory' => $redirectFactory,
            'getAuthorization' => $authorization,
        ] as $method => $value) {
            $context->method($method)->willReturn($value);
        }
        return [$context, $redirect, $messages];
    }
}
