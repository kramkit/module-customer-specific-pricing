<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Controller\Adminhtml\Bulk;

use KramKit\CustomerSpecificPricing\Model\Agreement\BulkRenewalWorkflow;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

abstract class PostAction extends BulkAction implements HttpPostActionInterface
{
    public function __construct(
        Context $context,
        BulkRenewalWorkflow $workflow,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context, $workflow);
    }

    public function execute(): Redirect
    {
        $redirect = $this->resultRedirectFactory->create();
        if (!$this->getRequest()->isPost() || !$this->_formKeyValidator->validate($this->getRequest())) {
            $this->messageManager->addErrorMessage(__('Invalid form key. Refresh the page and try again.'));
            return $redirect->setPath('*/*/index');
        }
        try {
            $this->executeOperation();
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (\Throwable $error) {
            $this->logger->critical($error);
            $this->messageManager->addErrorMessage(
                __('The mass renewal could not be completed. Review the agreement workbench before trying again.')
            );
        }
        return $redirect->setPath('*/*/index');
    }

    abstract protected function executeOperation(): void;
}
