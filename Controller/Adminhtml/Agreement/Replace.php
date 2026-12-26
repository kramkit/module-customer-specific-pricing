<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Controller\Adminhtml\Agreement;

use KramKit\CustomerSpecificPricing\Model\Agreement\Replacement;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Replace extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_CustomerSpecificPricing::manage';

    public function __construct(
        Context $context,
        private readonly Replacement $replacement,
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
        $agreementId = 0;
        try {
            $actorId = (int) ($this->_auth->getUser() ? $this->_auth->getUser()->getId() : 0);
            if ($actorId <= 0) {
                throw new LocalizedException(__('Sign in to the Admin again before replacing an agreement.'));
            }
            $post = $this->getRequest()->getPostValue();
            $input = [];
            foreach (['agreement_id', 'snapshot', 'price_type', 'price_value', 'confirm'] as $field) {
                $value = is_array($post) ? ($post[$field] ?? '') : '';
                if (!is_scalar($value)) {
                    throw new LocalizedException(__('The replacement form contains an invalid value.'));
                }
                $input[$field] = trim((string) $value);
            }
            if (!ctype_digit($input['agreement_id']) || (int) $input['agreement_id'] <= 0 || $input['confirm'] !== '1') {
                throw new LocalizedException(__('Confirm the agreement replacement before continuing.'));
            }
            $agreementId = (int) $input['agreement_id'];
            $newId = $this->replacement->replace($agreementId, [
                'price_type' => $input['price_type'], 'price_value' => $input['price_value']
            ], $actorId, $input['snapshot']);
            $this->messageManager->addSuccessMessage(__('Agreement #%1 replaced agreement #%2 atomically.', $newId, $agreementId));
            return $redirect->setPath('*/*/index', ['agreement_id' => $newId]);
        } catch (LocalizedException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
        } catch (\Throwable $exception) {
            $this->logger->critical($exception);
            $this->messageManager->addErrorMessage(__('The agreement could not be replaced. No replacement was saved. Try again or check the application logs.'));
        }
        return $redirect->setPath('*/*/index', $agreementId > 0 ? ['replace_id' => $agreementId] : []);
    }
}
