<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Adminhtml;

use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Agreement\Renew;
use KramKit\CustomerSpecificPricing\Model\Agreement\InputValidator;
use KramKit\CustomerSpecificPricing\Model\Agreement\Renewal;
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class RenewActionTest extends TestCase
{
    private const CHANGES = ['price_type' => 'fixed', 'price_value' => '12.5000', 'ends_at' => null, 'reference' => 'Renew'];

    private Context $context;
    private Http $request;
    private Validator $formKey;
    private Auth $auth;
    private Session $session;
    private ManagerInterface $messages;
    private Renewal $renewal;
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
        $this->renewal = $this->createMock(Renewal::class);
        $this->redirect = $this->createMock(Redirect::class);
        $redirectFactory = $this->createStub(RedirectFactory::class);
        $redirectFactory->method('create')->willReturn($this->redirect);
        foreach ([
            'getRequest' => $this->request, 'getFormKeyValidator' => $this->formKey,
            'getAuth' => $this->auth, 'getSession' => $this->session,
            'getMessageManager' => $this->messages, 'getResultRedirectFactory' => $redirectFactory
        ] as $method => $value) {
            $this->context->method($method)->willReturn($value);
        }
    }

    public function testPreviewStoresValidatedTermsWithoutScheduling(): void
    {
        $this->allowPost([
            'intent' => 'review', 'agreement_id' => '12', 'snapshot' => 'snapshot', 'price_type' => 'fixed',
            'price_value' => '12.5', 'ends_at' => '', 'reference' => 'Renew', 'customer_id' => '999'
        ]);
        $terms = self::CHANGES + ['customer_id' => 17, 'starts_at' => '2099-01-01 00:00:00'];
        $this->renewal->expects(self::once())->method('preview')->with(12, [
            'price_type' => 'fixed', 'price_value' => '12.5', 'ends_at' => '', 'reference' => 'Renew'
        ], 'snapshot')->willReturn($terms);
        $this->renewal->expects(self::never())->method('schedule');
        $this->messages->expects(self::never())->method('addErrorMessage');
        $this->redirect->expects(self::once())->method('setPath')->with('*/*/index', self::callback(
            static fn (array $params): bool => $params['renew_id'] === 12 && strlen($params['renew_review']) === 32
        ))->willReturnSelf();
        $this->action()->execute();
        $review = $this->session->getData(Renew::REVIEW_KEY);
        self::assertSame($terms, $review['terms']);
        self::assertSame(7, $review['actor_id']);
    }

    public function testConfirmationSchedulesOnlyReviewedTermsForAuthenticatedAdmin(): void
    {
        self::assertSame('KramKit_CustomerSpecificPricing::manage', Renew::ADMIN_RESOURCE);
        $this->allowPost($this->confirmedPost() + ['price_value' => '4.99', 'created_by' => '77', 'starts_at' => ''], 7);
        $this->storeReview();
        $this->renewal->expects(self::once())->method('schedule')->with(12, self::CHANGES, 7, 'snapshot')->willReturn(13);
        $this->redirect->expects(self::once())->method('setPath')->with('*/*/index', ['agreement_id' => 13])->willReturnSelf();
        $this->messages->expects(self::once())->method('addSuccessMessage');
        $this->action()->execute();
        self::assertNull($this->session->getData(Renew::REVIEW_KEY));
    }

    #[DataProvider('invalidConfirmations')]
    public function testConfirmationRejectsMissingAcknowledgementStaleTokenAndWrongActor(array $changes, int $actorId): void
    {
        $this->allowPost(array_replace($this->confirmedPost(), $changes), $actorId);
        $this->storeReview();
        $this->renewal->expects(self::never())->method('schedule');
        $this->redirect->expects(self::once())->method('setPath')->willReturnSelf();
        $this->messages->expects(self::once())->method('addErrorMessage');
        $this->action()->execute();
    }

    public static function invalidConfirmations(): iterable
    {
        yield 'missing acknowledgement' => [['confirm' => ''], 7];
        yield 'wrong review token' => [['review_token' => 'stale'], 7];
        yield 'other admin actor' => [[], 8];
        yield 'no admin actor' => [[], 0];
    }

    public function testFormKeyIsRequiredBeforeHandlingReviewOrConfirmation(): void
    {
        $this->request->method('isPost')->willReturn(true);
        $this->formKey->expects(self::once())->method('validate')->willReturn(false);
        $this->renewal->expects(self::never())->method('preview');
        $this->renewal->expects(self::never())->method('schedule');
        $this->redirect->expects(self::once())->method('setPath')->with('*/*/index')->willReturnSelf();
        $this->messages->expects(self::once())->method('addErrorMessage');
        $this->action()->execute();
    }

    private function allowPost(array $post, int $actorId = 7): void
    {
        $this->request->method('isPost')->willReturn(true);
        $this->request->method('getPostValue')->willReturn($post);
        $this->formKey->expects(self::once())->method('validate')->willReturn(true);
        $this->auth->method('getUser')->willReturn($actorId ? new DataObject(['id' => $actorId]) : null);
    }

    private function storeReview(): void
    {
        $this->session->setData(Renew::REVIEW_KEY, [
            'agreement_id' => 12, 'actor_id' => 7, 'snapshot' => 'snapshot', 'token' => 'review-token', 'expires_at' => time() + 900,
            'terms' => self::CHANGES + ['customer_id' => 17, 'starts_at' => '2099-01-01 00:00:00']
        ]);
    }

    private function confirmedPost(): array
    {
        return ['intent' => 'confirm', 'agreement_id' => '12', 'review_token' => 'review-token', 'confirm' => '1'];
    }

    private function action(): Renew
    {
        return new Renew($this->context, $this->renewal, new InputValidator(), new NullLogger());
    }
}
