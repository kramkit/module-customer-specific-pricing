<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Adminhtml;

use KramKit\CustomerSpecificPricing\Block\Adminhtml\PriceList;
use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Pricelist\Index;
use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Pricelist\Simulate;
use KramKit\CustomerSpecificPricing\Model\PriceList\Impact;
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
use Psr\Log\NullLogger;

final class PriceListSimulationTest extends TestCase
{
    private const SNAPSHOT = 'e1f68de271be158eb3091efbb66915d225605b4af04d5f3cb58fc2472666de50';
    private const INPUT = ['store_id' => '4', 'customer_id' => '7', 'sku' => ' Éxact ', 'qty' => '2.0001'];

    #[DataProvider('permissions')]
    public function testSimulationRequiresBothPermissions(array $allowed, bool $expected): void
    {
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(
            static fn (string $resource): bool => in_array($resource, $allowed, true)
        );
        $context = $this->createStub(Context::class);
        $context->method('getAuthorization')->willReturn($authorization);
        $action = new Simulate($context, $this->createStub(Impact::class), $this->createStub(PageFactory::class), new NullLogger());
        self::assertInstanceOf(HttpPostActionInterface::class, $action);
        self::assertSame($expected, (new \ReflectionMethod($action, '_isAllowed'))->invoke($action));
    }

    public static function permissions(): iterable
    {
        yield 'both permissions' => [[Index::ADMIN_RESOURCE, Simulate::ADMIN_RESOURCE], true];
        yield 'lists only' => [[Index::ADMIN_RESOURCE], false];
        yield 'agreements only' => [[Simulate::ADMIN_RESOURCE], false];
        yield 'no permissions' => [[], false];
    }

    #[DataProvider('invalidForms')]
    public function testUntrustedFormsCannotSimulate(
        array $changes,
        string $paramKey,
        bool $isPost,
        bool $validKey,
        int $actorId,
        array $return
    ): void {
        [$context, $redirect, $messages] = $this->context($changes, $paramKey, $isPost, $validKey, $actorId);
        $messages->expects(self::once())->method('addErrorMessage');
        $redirect->expects(self::once())->method('setPath')->with('*/*/index', $return)->willReturnSelf();
        $impact = $this->createMock(Impact::class);
        $impact->expects(self::never())->method('run');
        $pages = $this->createMock(PageFactory::class);
        $pages->expects(self::never())->method('create');
        $action = new Simulate($context, $impact, $pages, new NullLogger());
        self::assertSame($redirect, $action->execute());
    }

    public static function invalidForms(): iterable
    {
        yield 'GET' => [[], 'form-key', false, true, 2, []];
        yield 'key only in query' => [['form_key' => null], 'form-key', true, true, 2, []];
        yield 'wrong form key' => [[], 'form-key', true, false, 2, []];
        yield 'empty key' => [['form_key' => ''], '', true, true, 2, []];
        yield 'missing actor' => [[], 'form-key', true, true, 0, []];
        yield 'invalid list ID' => [['list_id' => '4294967296'], 'form-key', true, true, 2, []];
        yield 'missing snapshot' => [['snapshot' => ''], 'form-key', true, true, 2, ['list_id' => 18]];
        yield 'array SKU' => [['sku' => ['ITEM']], 'form-key', true, true, 2, ['list_id' => 18]];
        yield 'malformed store ID' => [['store_id' => '4e1'], 'form-key', true, true, 2, ['list_id' => 18]];
    }

    public function testSimulationRendersTheSameReviewWithNoCache(): void
    {
        [$context, $redirect, $messages] = $this->context();
        $redirect->expects(self::never())->method('setPath');
        $messages->expects(self::never())->method('addErrorMessage');
        $prices = ['before' => ['price' => 12.0, 'source' => 'native'], 'after' => ['price' => 8.0, 'source' => 'this_list']];
        $impact = $this->createMock(Impact::class);
        $impact->expects(self::once())->method('run')->with(18, self::SNAPSHOT, 4, 7, ' Éxact ', '2.0001')
            ->willReturn($prices);

        $block = $this->createMock(PriceList::class);
        $block->expects(self::once())->method('setImpact')->with(
            18,
            self::SNAPSHOT,
            ['store_id' => 4, 'customer_id' => 7] + self::INPUT,
            $prices
        );
        $layout = $this->createStub(LayoutInterface::class);
        $layout->method('getBlock')->willReturn($block);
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
        $action = new Simulate($context, $impact, $pages, new NullLogger());
        self::assertSame($page, $action->execute());
    }

    public function testStaleSimulationRedirectsWithoutPassingAlongPricingOrInput(): void
    {
        [$context, $redirect, $messages] = $this->context();
        $messages->expects(self::once())->method('addErrorMessage')->with('Refresh the review.');
        $redirect->expects(self::once())->method('setPath')->with('*/*/index', ['list_id' => 18])->willReturnSelf();
        $impact = $this->createMock(Impact::class);
        $impact->expects(self::once())->method('run')->willThrowException(new LocalizedException(__('Refresh the review.')));
        $pages = $this->createMock(PageFactory::class);
        $pages->expects(self::never())->method('create');
        $action = new Simulate($context, $impact, $pages, new NullLogger());
        self::assertSame($redirect, $action->execute());
    }

    private function context(
        array $changes = [],
        string $paramKey = 'form-key',
        bool $isPost = true,
        bool $validKey = true,
        int $actor = 2
    ): array {
        $post = $changes + self::INPUT + ['form_key' => 'form-key', 'list_id' => '18', 'snapshot' => self::SNAPSHOT];
        $request = $this->createStub(Http::class);
        $request->method('isPost')->willReturn($isPost);
        $request->method('getParam')->willReturn($paramKey);
        $request->method('getPostValue')->willReturnCallback(
            static fn (string $field, mixed $default = null): mixed => $post[$field] ?? $default
        );
        $validator = $this->createMock(Validator::class);
        $validator->expects($isPost && $paramKey !== '' && $post['form_key'] === $paramKey ? self::once() : self::never())
            ->method('validate')->with($request)->willReturn($validKey);
        $auth = $this->createStub(Auth::class);
        $auth->method('getUser')->willReturn($actor > 0 ? new DataObject(['id' => $actor]) : null);
        $messages = $this->createMock(ManagerInterface::class);
        $redirect = $this->createMock(Redirect::class);
        $redirectFactory = $this->createStub(RedirectFactory::class);
        $redirectFactory->method('create')->willReturn($redirect);
        $context = $this->createStub(Context::class);
        foreach ([
            'getRequest' => $request, 'getFormKeyValidator' => $validator, 'getAuth' => $auth,
            'getMessageManager' => $messages, 'getResultRedirectFactory' => $redirectFactory,
        ] as $method => $value) {
            $context->method($method)->willReturn($value);
        }
        return [$context, $redirect, $messages];
    }
}
