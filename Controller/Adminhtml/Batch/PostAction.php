<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Controller\Adminhtml\Batch;

use KramKit\CustomerSpecificPricing\Model\Import\AdminBatchWorkflow;
use KramKit\CustomerSpecificPricing\Model\Import\ImportException;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

abstract class PostAction extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_CustomerSpecificPricing::manage';

    public function __construct(
        Context $context,
        protected readonly AdminBatchWorkflow $workflow,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $redirect = $this->resultRedirectFactory->create();
        if (!$this->getRequest()->isPost() || !$this->_formKeyValidator->validate($this->getRequest())) {
            $this->messageManager->addErrorMessage(__('Invalid form key. Refresh the page and try again.'));
            return $redirect->setPath('*/*/index');
        }

        $params = [];
        try {
            $params = $this->executeOperation();
        } catch (ImportException | LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (\Throwable $error) {
            $this->logger->critical($error);
            $this->messageManager->addErrorMessage(__('The operation could not be completed. Check batch history before trying again.'));
        }
        return $redirect->setPath('*/*/index', $params);
    }

    abstract protected function executeOperation(): array;
}
