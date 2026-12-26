<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Controller\Adminhtml\Agreement;

use KramKit\CustomerSpecificPricing\Model\Pricing\Simulator;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Explain extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_CustomerSpecificPricing::view';
    public const RESULT_KEY = 'kramkit_customer_pricing_explanation';

    public function __construct(
        Context $context,
        private readonly Simulator $simulator,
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
        $this->_session->unsetData(self::RESULT_KEY);
        try {
            $post = $this->getRequest()->getPostValue();
            $input = [];
            foreach (['store_id', 'customer_id', 'sku', 'qty'] as $field) {
                $value = is_array($post) ? ($post[$field] ?? '') : '';
                if (!is_scalar($value)) {
                    throw new LocalizedException(__('The simulation form contains an invalid value.'));
                }
                $input[$field] = $field === 'sku' ? (string) $value : trim((string) $value);
            }
            foreach (['store_id', 'customer_id'] as $field) {
                if (!ctype_digit($input[$field]) || (int) $input[$field] <= 0) {
                    throw new LocalizedException(__('Choose a store view and enter a positive customer ID.'));
                }
            }
            $result = $this->simulator->run(
                (int) $input['store_id'],
                (int) $input['customer_id'],
                $input['sku'],
                $input['qty']
            );
            $this->_session->setData(self::RESULT_KEY, ['input' => $input, 'result' => $result]);
        } catch (LocalizedException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
        } catch (\Throwable $exception) {
            $this->logger->critical($exception);
            $this->messageManager->addErrorMessage(__('The price could not be simulated. Try again or check the application logs.'));
        }
        return $redirect->setPath('*/*/index');
    }
}
