<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Controller\Adminhtml\Agreement;

use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Create extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_CustomerSpecificPricing::manage';
    public const FORM_DATA_KEY = 'kramkit_customer_pricing_form';
    private const FIELDS = [
        'website_id', 'customer_id', 'sku', 'min_qty', 'price_type', 'price_value',
        'starts_at', 'ends_at', 'reference'
    ];

    public function __construct(
        Context $context,
        private readonly AgreementManager $agreementManager,
        private readonly StoreManagerInterface $storeManager,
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

        $input = [];
        try {
            $actorId = (int) ($this->_auth->getUser() ? $this->_auth->getUser()->getId() : 0);
            if ($actorId <= 0) {
                throw new LocalizedException(__('Sign in to the Admin again before creating an agreement.'));
            }
            $post = $this->getRequest()->getPostValue();
            foreach (self::FIELDS as $field) {
                $value = is_array($post) ? ($post[$field] ?? '') : '';
                if (!is_scalar($value) && $value !== null) {
                    throw new LocalizedException(__('The agreement form contains an invalid value.'));
                }
                $input[$field] = $field === 'sku' ? (string) $value : trim((string) $value);
            }
            $this->_session->setData(self::FORM_DATA_KEY, $input);
            if (!preg_match('/^([1-9][0-9]*):([A-Z]{3})$/D', $input['website_id'], $websiteSelection)) {
                throw new LocalizedException(__('Select a website for this agreement.'));
            }
            $websiteId = (int) $websiteSelection[1];
            $website = $this->storeManager->getWebsite($websiteId);
            $input['currency_code'] = (string) $website->getBaseCurrencyCode();
            if ($websiteSelection[2] !== $input['currency_code']) {
                throw new LocalizedException(__('The website base currency has changed. Refresh the page and review the price before submitting again.'));
            }
            $input['website_id'] = $websiteId;
            $input['min_qty'] = $input['min_qty'] !== '' ? $input['min_qty'] : '1';
            $agreementId = $this->agreementManager->create($input, $actorId);
            $this->_session->unsetData(self::FORM_DATA_KEY);
            $this->messageManager->addSuccessMessage(__('Agreement #%1 has been created.', $agreementId));
            return $redirect->setPath('*/*/index', ['agreement_id' => $agreementId]);
        } catch (LocalizedException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
        } catch (\Throwable $exception) {
            $this->logger->critical($exception);
            $this->messageManager->addErrorMessage(__('The agreement could not be created. Try again or check the application logs.'));
        }
        return $redirect->setPath('*/*/index');
    }
}
