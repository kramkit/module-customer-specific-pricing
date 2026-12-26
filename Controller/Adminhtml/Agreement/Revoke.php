<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Controller\Adminhtml\Agreement;

use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Revoke extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_CustomerSpecificPricing::manage';

    public function __construct(
        Context $context,
        private readonly AgreementManager $agreementManager,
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
        try {
            $actorId = (int) ($this->_auth->getUser() ? $this->_auth->getUser()->getId() : 0);
            if ($actorId <= 0) {
                throw new LocalizedException(__('Sign in to the Admin again before revoking an agreement.'));
            }
            $agreementId = $this->getRequest()->getPost('agreement_id');
            if (!is_scalar($agreementId) || !ctype_digit((string) $agreementId) || (int) $agreementId <= 0) {
                throw new LocalizedException(__('Select a valid agreement to revoke.'));
            }
            $this->agreementManager->revoke((int) $agreementId, $actorId);
            $this->messageManager->addSuccessMessage(__('Agreement #%1 has been revoked.', $agreementId));
            return $redirect->setPath('*/*/index', ['agreement_id' => (int) $agreementId]);
        } catch (LocalizedException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
        } catch (\Throwable $exception) {
            $this->logger->critical($exception);
            $this->messageManager->addErrorMessage(__('The agreement could not be revoked. Try again or check the application logs.'));
        }
        return $redirect->setPath('*/*/index');
    }
}
