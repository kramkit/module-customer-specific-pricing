<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Adminhtml;

use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Agreement\Create;
use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Agreement\Explain;
use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Agreement\Revoke;
use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Agreement\Replace;
use KramKit\CustomerSpecificPricing\Model\Agreement\Replacement;
use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use KramKit\CustomerSpecificPricing\Model\Pricing\Simulator;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Auth;
use Magento\Backend\Model\Session;
use Magento\Backend\Model\View\Result\Redirect;
use Magento\Backend\Model\View\Result\RedirectFactory;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\DataObject;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Session\Storage;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class AgreementActionsTest extends TestCase
{
    private Context $context;
    private Http $request;
    private Validator $formKey;
    private Auth $auth;
    private Session $session;
    private ManagerInterface $messages;
    private AgreementManager $manager;
    private StoreManagerInterface $stores;
    private LoggerInterface $logger;
    private Redirect $redirect;

    protected function setUp(): void
    {
        $this->context = $this->createStub(Context::class);
        $this->request = $this->createStub(Http::class);
        $this->formKey = $this->createMock(Validator::class);
        $this->auth = $this->createStub(Auth::class);
        $this->session = (new \ReflectionClass(Session::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($this->session, 'storage'))->setValue($this->session, new Storage());
        $this->messages = $this->createMock(ManagerInterface::class);
        $this->manager = $this->createMock(AgreementManager::class);
        $this->stores = $this->createStub(StoreManagerInterface::class);
        $this->logger = $this->createStub(LoggerInterface::class);
        $this->redirect = $this->createStub(Redirect::class);
        $this->redirect->method('setPath')->willReturnSelf();
        $factory = $this->createStub(RedirectFactory::class);
        $factory->method('create')->willReturnCallback(fn () => $this->redirect);
        foreach ([
            'getRequest' => $this->request,
            'getFormKeyValidator' => $this->formKey,
            'getAuth' => $this->auth,
            'getSession' => $this->session,
            'getMessageManager' => $this->messages,
            'getResultRedirectFactory' => $factory
        ] as $method => $value) {
            $this->context->method($method)->willReturn($value);
        }
    }

    public function testCreateRejectsGetWithoutCallingManager(): void
    {
        $this->request->method('isPost')->willReturn(false);
        $this->formKey->expects(self::never())->method('validate');
        $this->manager->expects(self::never())->method('create');
        $this->messages->expects(self::once())->method('addErrorMessage');
        self::assertSame($this->redirect, $this->createAction()->execute());
    }

    public function testCreateRejectsInvalidFormKey(): void
    {
        $this->request->method('isPost')->willReturn(true);
        $this->formKey->expects(self::once())->method('validate')->willReturn(false);
        $this->manager->expects(self::never())->method('create');
        $this->messages->expects(self::once())->method('addErrorMessage');
        $this->createAction()->execute();
    }

    public function testCreateRejectsMissingAuthenticatedActor(): void
    {
        $this->allowPost();
        $this->auth->method('getUser')->willReturn(null);
        $this->manager->expects(self::never())->method('create');
        $this->messages->expects(self::once())->method('addErrorMessage');
        $this->createAction()->execute();
    }

    public function testCreateRefusesStaleWebsiteCurrency(): void
    {
        $this->allowPost();
        $this->authenticate();
        $this->request->method('getPostValue')->willReturn($this->validInput());
        $website = $this->createStub(Website::class);
        $website->method('getBaseCurrencyCode')->willReturn('EUR');
        $this->stores->method('getWebsite')->willReturn($website);
        $this->manager->expects(self::never())->method('create');
        $this->messages->expects(self::once())->method('addErrorMessage')->with(self::callback(
            static fn ($message): bool => str_contains((string) $message, 'base currency has changed')
        ));
        $this->createAction()->execute();
    }

    public function testCreateUsesLiveCurrencyAuthenticatedActorAndWhitelistedFields(): void
    {
        $this->allowPost();
        $this->authenticate();
        $input = $this->validInput();
        $this->request->method('getPostValue')->willReturn($input + ['currency_code' => 'EUR', 'created_by' => 999]);
        $website = $this->createStub(Website::class);
        $website->method('getBaseCurrencyCode')->willReturn('USD');
        $this->stores->method('getWebsite')->willReturn($website);
        $expected = $input;
        $expected['website_id'] = 3;
        $expected['currency_code'] = 'USD';
        $this->manager->expects(self::once())->method('create')->with($expected, 17)->willReturn(42);
        $this->messages->expects(self::once())->method('addSuccessMessage');
        $this->redirect = $this->createMock(Redirect::class);
        $this->redirect->method('setPath')->willReturnSelf();
        $this->redirect->expects(self::once())->method('setPath')->with('*/*/index', ['agreement_id' => 42]);
        $this->createAction()->execute();
        self::assertNull($this->session->getData(Create::FORM_DATA_KEY));
    }

    public function testRevokeRequiresFormKeyBeforeServiceCall(): void
    {
        $this->request->method('isPost')->willReturn(true);
        $this->formKey->expects(self::once())->method('validate')->willReturn(false);
        $this->manager->expects(self::never())->method('revoke');
        $this->messages->expects(self::once())->method('addErrorMessage');
        $this->revokeAction()->execute();
    }

    public function testRevokeRejectsArrayId(): void
    {
        $this->allowPost();
        $this->authenticate();
        $this->request->method('getPost')->willReturn(['42']);
        $this->manager->expects(self::never())->method('revoke');
        $this->messages->expects(self::once())->method('addErrorMessage');
        $this->revokeAction()->execute();
    }

    public function testRevokePassesOnlyIdAndAuthenticatedActor(): void
    {
        $this->allowPost();
        $this->authenticate();
        $this->request->method('getPost')->willReturn('42');
        $this->manager->expects(self::once())->method('revoke')->with(42, 17);
        $this->messages->expects(self::once())->method('addSuccessMessage');
        $this->revokeAction()->execute();
    }

    public function testUnexpectedFailuresUseGenericMessage(): void
    {
        $this->allowPost();
        $this->authenticate();
        $this->request->method('getPost')->willReturn('42');
        $exception = new \RuntimeException('Sensitive database details');
        $this->manager->expects(self::once())->method('revoke')->willThrowException($exception);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects(self::once())->method('critical')->with($exception);
        $this->messages->expects(self::once())->method('addErrorMessage')->with(self::callback(
            static fn ($message): bool => !str_contains((string) $message, 'Sensitive')
        ));
        $this->revokeAction()->execute();
    }

    public function testExplainUsesPostAndStoresResultWithoutQueryParameters(): void
    {
        $this->allowPost();
        $input = ['store_id' => '2', 'customer_id' => '17', 'sku' => ' SKU-Ü ', 'qty' => '2.5'];
        $this->request->method('getPostValue')->willReturn($input);
        $simulator = $this->createMock(Simulator::class);
        $result = ['enabled' => false, 'price' => 10.0];
        $simulator->expects(self::once())->method('run')->with(2, 17, ' SKU-Ü ', '2.5')->willReturn($result);
        $this->manager->expects(self::never())->method('create');
        $this->messages->expects(self::never())->method('addErrorMessage');
        $this->redirect = $this->createMock(Redirect::class);
        $this->redirect->method('setPath')->willReturnSelf();
        $this->redirect->expects(self::once())->method('setPath')->with('*/*/index');
        (new Explain($this->context, $simulator, $this->logger))->execute();
        self::assertSame(['input' => $input, 'result' => $result], $this->session->getData(Explain::RESULT_KEY));
    }

    public function testExplainRejectsInvalidFormKey(): void
    {
        $this->request->method('isPost')->willReturn(true);
        $this->formKey->expects(self::once())->method('validate')->willReturn(false);
        $simulator = $this->createMock(Simulator::class);
        $simulator->expects(self::never())->method('run');
        $this->manager->expects(self::never())->method('create');
        $this->messages->expects(self::once())->method('addErrorMessage');
        (new Explain($this->context, $simulator, $this->logger))->execute();
    }

    public function testReplacementUsesReviewedContractAndAuthenticatedActor(): void
    {
        $this->allowPost();
        $this->authenticate();
        $snapshot = str_repeat('a', 64);
        $this->request->method('getPostValue')->willReturn([
            'agreement_id' => '12', 'snapshot' => $snapshot, 'price_type' => 'fixed',
            'price_value' => '13.5', 'confirm' => '1', 'customer_id' => '999', 'created_by' => '999'
        ]);
        $replacement = $this->createMock(Replacement::class);
        $replacement->expects(self::once())->method('replace')->with(
            12, ['price_type' => 'fixed', 'price_value' => '13.5'], 17, $snapshot
        )->willReturn(13);
        $this->manager->expects(self::never())->method('create');
        $this->messages->expects(self::once())->method('addSuccessMessage');
        $this->redirect = $this->createMock(Redirect::class);
        $this->redirect->expects(self::once())->method('setPath')->with('*/*/index', ['agreement_id' => 13])->willReturnSelf();
        (new Replace($this->context, $replacement, $this->logger))->execute();
    }

    public function testReplacementRequiresFormKey(): void
    {
        $this->request->method('isPost')->willReturn(true);
        $this->formKey->expects(self::once())->method('validate')->willReturn(false);
        $replacement = $this->createMock(Replacement::class);
        $replacement->expects(self::never())->method('replace');
        $this->manager->expects(self::never())->method('create');
        $this->messages->expects(self::once())->method('addErrorMessage');
        (new Replace($this->context, $replacement, $this->logger))->execute();
    }

    public function testReplacementRequiresExplicitConfirmation(): void
    {
        $this->allowPost();
        $this->authenticate();
        $this->request->method('getPostValue')->willReturn([
            'agreement_id' => '12', 'snapshot' => str_repeat('a', 64), 'price_type' => 'fixed', 'price_value' => '13.5'
        ]);
        $replacement = $this->createMock(Replacement::class);
        $replacement->expects(self::never())->method('replace');
        $this->manager->expects(self::never())->method('create');
        $this->messages->expects(self::once())->method('addErrorMessage');
        (new Replace($this->context, $replacement, $this->logger))->execute();
    }

    public function testReplacementRequiresAuthenticatedAdmin(): void
    {
        $this->allowPost();
        $this->auth->method('getUser')->willReturn(null);
        $replacement = $this->createMock(Replacement::class);
        $replacement->expects(self::never())->method('replace');
        $this->manager->expects(self::never())->method('create');
        $this->messages->expects(self::once())->method('addErrorMessage');
        (new Replace($this->context, $replacement, $this->logger))->execute();
    }

    private function allowPost(): void
    {
        $this->request->method('isPost')->willReturn(true);
        $this->formKey->expects(self::once())->method('validate')->willReturn(true);
    }

    private function authenticate(): void
    {
        $this->auth->method('getUser')->willReturn(new DataObject(['id' => 17]));
    }

    private function validInput(): array
    {
        return [
            'website_id' => '3:USD', 'customer_id' => '23', 'sku' => ' SKU-Ü ', 'min_qty' => '1',
            'price_type' => 'fixed', 'price_value' => '12.5000', 'starts_at' => '', 'ends_at' => '',
            'reference' => 'Quote-2026'
        ];
    }

    private function createAction(): Create
    {
        return new Create($this->context, $this->manager, $this->stores, $this->logger);
    }

    private function revokeAction(): Revoke
    {
        return new Revoke($this->context, $this->manager, $this->logger);
    }
}
