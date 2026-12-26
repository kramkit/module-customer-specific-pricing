<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Adminhtml;

use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Bulk\Apply;
use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Bulk\Review;
use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Bulk\Start;
use KramKit\CustomerSpecificPricing\Model\Agreement\BulkRenewalWorkflow;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Redirect;
use Magento\Backend\Model\View\Result\RedirectFactory;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Message\ManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class BulkRenewalActionsTest extends TestCase
{
    #[DataProvider('postActions')]
    public function testPostRequiresFormKey(string $class, string $operation): void
    {
        $request = $this->createStub(Http::class);
        $request->method('isPost')->willReturn(true);
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validate')->with($request)->willReturn(false);
        $redirect = $this->createMock(Redirect::class);
        $redirect->expects(self::once())->method('setPath')->with('*/*/index')->willReturnSelf();
        $factory = $this->createStub(RedirectFactory::class);
        $factory->method('create')->willReturn($redirect);
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects(self::once())->method('addErrorMessage');
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getFormKeyValidator')->willReturn($validator);
        $context->method('getResultRedirectFactory')->willReturn($factory);
        $context->method('getMessageManager')->willReturn($messages);
        $workflow = $this->createMock(BulkRenewalWorkflow::class);
        $workflow->expects(self::never())->method($operation);
        $action = new $class($context, $workflow, $this->createStub(LoggerInterface::class));
        self::assertInstanceOf(HttpPostActionInterface::class, $action);
        self::assertSame($redirect, $action->execute());
    }

    public static function postActions(): iterable
    {
        yield [Review::class, 'preview'];
        yield [Apply::class, 'apply'];
        yield [Start::class, 'startDraft'];
    }
}
