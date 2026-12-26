<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Adminhtml;

use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Batch\ApplyImport;
use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Batch\ApplyUndo;
use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Batch\Index;
use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Batch\PreviewImport;
use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Batch\PreviewUndo;
use KramKit\CustomerSpecificPricing\Model\Import\AdminBatchWorkflow;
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

final class BatchActionsTest extends TestCase
{
    #[DataProvider('postActions')]
    public function testBatchPostRoutesRejectInvalidFormKeysWithoutStartingWork(string $class, string $operation): void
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
        $workflow = $this->createMock(AdminBatchWorkflow::class);
        $workflow->expects(self::never())->method($operation);
        $action = new $class($context, $workflow, $this->createStub(LoggerInterface::class));
        self::assertInstanceOf(HttpPostActionInterface::class, $action);
        self::assertSame('KramKit_CustomerSpecificPricing::manage', $class::ADMIN_RESOURCE);
        self::assertSame($redirect, $action->execute());
    }

    public function testHistoryRequiresManagementPermission(): void
    {
        self::assertSame('KramKit_CustomerSpecificPricing::manage', Index::ADMIN_RESOURCE);
    }

    public static function postActions(): iterable
    {
        yield [PreviewImport::class, 'previewImport'];
        yield [ApplyImport::class, 'applyImport'];
        yield [PreviewUndo::class, 'previewUndo'];
        yield [ApplyUndo::class, 'applyUndo'];
    }
}
