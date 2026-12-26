<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Adminhtml;

use KramKit\CustomerSpecificPricing\Block\Adminhtml\PriceList;
use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Pricelist\Decide;
use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Pricelist\Index;
use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Pricelist\Submit;
use KramKit\CustomerSpecificPricing\Model\PriceList\Manager;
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

final class PriceListActionsTest extends TestCase
{
    private const DECISION = [
        'list_id' => '18', 'decision' => 'publish', 'snapshot' => 'reviewed-snapshot', 'confirm' => '1'
    ];

    private Context $context;
    private Http $request;
    private Validator $validator;
    private Auth $auth;
    private AuthorizationInterface $authorization;
    private ManagerInterface $messages;
    private Manager $manager;
    private Redirect $redirect;

    protected function setUp(): void
    {
        $this->context = $this->createStub(Context::class);
        $this->authorization = $this->createStub(AuthorizationInterface::class);
        $this->context->method('getAuthorization')->willReturn($this->authorization);
        $this->manager = $this->createStub(Manager::class);
    }

    private function prepareMutation(): void
    {
        $this->request = $this->createStub(Http::class);
        $this->validator = $this->createMock(Validator::class);
        $this->auth = $this->createStub(Auth::class);
        $this->messages = $this->createMock(ManagerInterface::class);
        $this->manager = $this->createMock(Manager::class);
        $this->redirect = $this->createMock(Redirect::class);
        $redirectFactory = $this->createStub(RedirectFactory::class);
        $redirectFactory->method('create')->willReturn($this->redirect);
        foreach ([
            'getRequest' => $this->request,
            'getFormKeyValidator' => $this->validator,
            'getAuth' => $this->auth,
            'getMessageManager' => $this->messages,
            'getResultRedirectFactory' => $redirectFactory
        ] as $method => $value) {
            $this->context->method($method)->willReturn($value);
        }
    }

    public function testViewAndMutationPermissionsAreSeparate(): void
    {
        self::assertSame('KramKit_CustomerSpecificPricing::lists', Index::ADMIN_RESOURCE);
        self::assertSame('KramKit_CustomerSpecificPricing::lists_edit', Submit::ADMIN_RESOURCE);
        self::assertSame('KramKit_CustomerSpecificPricing::lists_publish', Decide::ADMIN_RESOURCE);
        $this->authorization->method('isAllowed')->willReturnCallback(
            static fn (string $resource): bool => $resource !== Index::ADMIN_RESOURCE
        );
        $isAllowed = new \ReflectionMethod(Decide::class, '_isAllowed');
        self::assertFalse($isAllowed->invoke($this->decide()));
        self::assertFalse($isAllowed->invoke($this->submit()));
    }

    public function testViewPermissionAloneCannotMutate(): void
    {
        $this->authorization->method('isAllowed')->willReturnCallback(
            static fn (string $resource): bool => $resource === Index::ADMIN_RESOURCE
        );
        $isAllowed = new \ReflectionMethod(Decide::class, '_isAllowed');
        self::assertFalse($isAllowed->invoke($this->decide()));
        self::assertFalse($isAllowed->invoke($this->submit()));
    }

    #[DataProvider('postRouteFailures')]
    public function testMutationsRequireAValidPostedFormKeyAndActor(
        string $operation,
        string $postedKey,
        string $paramKey,
        bool $isPost,
        bool $keyIsValid,
        int $actor
    ): void {
        $this->prepareMutation();
        $this->request->method('isPost')->willReturn($isPost);
        $this->request->method('getPostValue')->willReturn($postedKey);
        $this->request->method('getParam')->willReturn($paramKey);
        $this->validator->expects($isPost && $postedKey === $paramKey ? self::once() : self::never())
            ->method('validate')->with($this->request)->willReturn($keyIsValid);
        $this->auth->method('getUser')->willReturn($actor > 0 ? new DataObject(['id' => $actor]) : null);
        $this->manager->expects(self::never())->method('submit');
        $this->manager->expects(self::never())->method('detail');
        $this->manager->expects(self::never())->method('decide');
        $this->messages->expects(self::once())->method('addErrorMessage');
        $this->redirect->expects(self::once())->method('setPath')->with('*/*/index')->willReturnSelf();
        $action = $this->$operation();
        self::assertInstanceOf(HttpPostActionInterface::class, $action);
        self::assertSame($this->redirect, $action->execute());
    }

    public static function postRouteFailures(): iterable
    {
        foreach (['submit', 'decide'] as $operation) {
            yield $operation . ' method' => [$operation, 'key', 'key', false, true, 7];
            yield $operation . ' query key' => [$operation, '', 'key', true, true, 7];
            yield $operation . ' bad key' => [$operation, 'key', 'key', true, false, 7];
            yield $operation . ' missing actor' => [$operation, 'key', 'key', true, true, 0];
        }
    }

    public function testSubmissionPreservesCsvAndUsesTheAuthenticatedActor(): void
    {
        $csv = "sku,min_qty,price_type,price_value,starts_at,ends_at,reference\r\nITEM-001,1,fixed,12.50,,,\r\n";
        $this->allowPost([
            'website_id' => '2', 'previous_id' => '15', 'code' => 'wholesale', 'name' => 'Wholesale',
            'currency_code' => 'CAD', 'customer_ids' => "23,\n39", 'csv' => $csv, 'confirm' => '1', 'actor_id' => '77'
        ]);
        $this->manager->expects(self::once())->method('submit')->with([
            'website_id' => 2, 'previous_id' => 15, 'code' => 'wholesale', 'name' => 'Wholesale',
            'currency_code' => 'CAD', 'customer_ids' => [23, 39], 'csv' => $csv
        ], 7)->willReturn(18);
        $this->expectRedirect(true);
        self::assertSame($this->redirect, $this->submit()->execute());
    }

    public function testInvalidSubmissionReturnsThePostedDraftForCorrection(): void
    {
        $draft = [
            'website_id' => '2', 'previous_id' => '15', 'code' => 'wholesale', 'name' => 'Wholesale',
            'currency_code' => 'CAD', 'customer_ids' => '23, 39', 'csv' => 'invalid CSV'
        ];
        $this->allowPost($draft + ['confirm' => '1']);
        $this->manager->expects(self::once())->method('submit')
            ->willThrowException(new LocalizedException(__('Invalid CSV')));
        $this->messages->expects(self::once())->method('addErrorMessage')->with('Invalid CSV');
        $this->redirect->expects(self::never())->method('setPath');

        $block = $this->createMock(PriceList::class);
        $block->expects(self::once())->method('setData')->with('submission', $draft)->willReturnSelf();
        $layout = $this->createStub(LayoutInterface::class);
        $layout->method('getBlock')->willReturn($block);
        $config = $this->createStub(Config::class);
        $config->method('getTitle')->willReturn($this->createStub(Title::class));
        $page = $this->createMock(Page::class);
        $page->expects(self::once())->method('addHandle')->with(Index::LAYOUT_HANDLE)->willReturnSelf();
        $page->expects(self::once())->method('setActiveMenu')->with(Index::ADMIN_RESOURCE)->willReturnSelf();
        $page->method('getLayout')->willReturn($layout);
        $page->method('getConfig')->willReturn($config);
        $pages = $this->createStub(PageFactory::class);
        $pages->method('create')->willReturn($page);
        $action = new Submit($this->context, $this->manager, new NullLogger(), $pages);
        self::assertSame($page, $action->execute());
    }

    #[DataProvider('blockedDecisions')]
    public function testDecisionRejectsUnconfirmedStaleSelfReviewAndUnacknowledgedRisks(
        array $postChanges,
        array $reviewChanges,
        bool $loadsDetail = true
    ): void {
        $this->allowPost(array_replace(self::DECISION, $postChanges));
        $this->manager->expects($loadsDetail ? self::once() : self::never())->method('detail')->with(18)
            ->willReturn($reviewChanges + $this->review());
        $this->manager->expects(self::never())->method('decide');
        $this->expectRedirect(false);
        self::assertSame($this->redirect, $this->decide()->execute());
    }

    public static function blockedDecisions(): iterable
    {
        yield 'missing confirmation' => [['confirm' => ''], [], false];
        yield 'unsupported action' => [['decision' => 'delete'], [], false];
        yield 'stale revision' => [[], ['snapshot' => 'different-snapshot']];
        yield 'self-publish' => [[], ['created_by' => 7]];
        yield 'self-reject' => [['decision' => 'reject'], ['created_by' => 7]];
        yield 'higher rows' => [[], ['changes' => ['higher_rows' => 1, 'removed_customers' => []]]];
        yield 'removed customers' => [[], ['changes' => ['higher_rows' => 0, 'removed_customers' => [514]]]];
    }

    #[DataProvider('decisions')]
    public function testDecisionWritesTheReviewedSnapshotWithTheAuthenticatedActor(
        string $decision,
        bool $acknowledged,
        int $author
    ): void {
        $this->allowPost(array_replace(self::DECISION, [
            'decision' => $decision,
            'approve_increase' => $acknowledged ? '1' : '',
            'actor_id' => '77'
        ]));
        $this->manager->expects(self::once())->method('detail')->with(18)->willReturn([
            'created_by' => $author,
            'changes' => ['higher_rows' => 2, 'removed_customers' => []]
        ] + $this->review());
        $this->manager->expects(self::once())->method('decide')
            ->with(18, $decision, 7, 'reviewed-snapshot', $acknowledged);
        $this->expectRedirect(true);
        self::assertSame($this->redirect, $this->decide()->execute());
    }

    public static function decisions(): iterable
    {
        yield ['publish', true, 3];
        yield ['reject', false, 3];
        yield ['retire', false, 7];
    }

    private function allowPost(array $post): void
    {
        $this->prepareMutation();
        $post['form_key'] = 'form-key';
        $this->request->method('isPost')->willReturn(true);
        $this->request->method('getParam')->willReturn('form-key');
        $this->request->method('getPostValue')->willReturnCallback(
            static fn (string $field, mixed $default = null): mixed => $post[$field] ?? $default
        );
        $this->validator->expects(self::once())->method('validate')->with($this->request)->willReturn(true);
        $this->auth->method('getUser')->willReturn(new DataObject(['id' => 7]));
    }

    private function expectRedirect(bool $success): void
    {
        $this->messages->expects(self::once())->method($success ? 'addSuccessMessage' : 'addErrorMessage');
        $this->redirect->expects(self::once())->method('setPath')->with('*/*/index', ['list_id' => 18])->willReturnSelf();
    }

    private function review(): array
    {
        return [
            'snapshot' => 'reviewed-snapshot',
            'created_by' => 3,
            'changes' => ['higher_rows' => 0, 'removed_customers' => []]
        ];
    }

    private function submit(): Submit
    {
        return new Submit($this->context, $this->manager, new NullLogger(), $this->createStub(PageFactory::class));
    }

    private function decide(): Decide
    {
        return new Decide($this->context, $this->manager, new NullLogger());
    }
}
