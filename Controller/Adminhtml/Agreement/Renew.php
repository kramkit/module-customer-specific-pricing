<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Controller\Adminhtml\Agreement;

use KramKit\CustomerSpecificPricing\Model\Agreement\InputValidator;
use KramKit\CustomerSpecificPricing\Model\Agreement\Renewal;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Renew extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_CustomerSpecificPricing::manage';
    public const REVIEW_KEY = 'kramkit_customer_pricing_renewal_review';
    private const TERM_FIELDS = ['price_type', 'price_value', 'ends_at', 'reference'];

    public function __construct(
        Context $context,
        private readonly Renewal $renewal,
        private readonly InputValidator $validator,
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
            $actorId = (int) ($this->_auth->getUser()?->getId() ?? 0);
            if ($actorId <= 0) {
                throw new LocalizedException(__('Sign in to the Admin again before scheduling a renewal.'));
            }
            $post = (array) $this->getRequest()->getPostValue();
            $agreementId = $this->validator->validateId($this->field($post, 'agreement_id'), 'agreement_id');
            $params['renew_id'] = $agreementId;

            if ($this->field($post, 'intent') === 'review') {
                $changes = [];
                foreach (self::TERM_FIELDS as $field) {
                    $changes[$field] = $this->field($post, $field);
                }
                $snapshot = $this->field($post, 'snapshot');
                $terms = $this->renewal->preview($agreementId, $changes, $snapshot);
                $token = bin2hex(random_bytes(16));
                $this->_session->setData(self::REVIEW_KEY, [
                    'agreement_id' => $agreementId,
                    'actor_id' => $actorId,
                    'snapshot' => $snapshot,
                    'token' => $token,
                    'expires_at' => time() + 900,
                    'terms' => $terms
                ]);
                return $redirect->setPath('*/*/index', $params + ['renew_review' => $token]);
            }

            $review = $this->_session->getData(self::REVIEW_KEY);
            if ($this->field($post, 'intent') !== 'confirm' || !is_array($review)
                || ($review['expires_at'] ?? 0) <= time()
                || $review['agreement_id'] !== $agreementId || $review['actor_id'] !== $actorId
                || !hash_equals($review['token'], $this->field($post, 'review_token'))
            ) {
                throw new LocalizedException(__('Review the renewal terms before scheduling.'));
            }
            if ($this->field($post, 'confirm') !== '1') {
                $params['renew_review'] = $review['token'];
                throw new LocalizedException(__('Confirm the reviewed renewal terms before scheduling.'));
            }

            $newId = $this->renewal->schedule(
                $agreementId,
                array_intersect_key($review['terms'], array_flip(self::TERM_FIELDS)),
                $actorId,
                $review['snapshot']
            );
            $this->_session->unsetData(self::REVIEW_KEY);
            $this->messageManager->addSuccessMessage(__('Agreement #%1 is scheduled to renew agreement #%2.', $newId, $agreementId));
            return $redirect->setPath('*/*/index', ['agreement_id' => $newId]);
        } catch (LocalizedException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
        } catch (\Throwable $exception) {
            $this->logger->critical($exception);
            $this->messageManager->addErrorMessage(__('The renewal could not be scheduled. Try again or check the application logs.'));
        }
        return $redirect->setPath('*/*/index', $params);
    }

    private function field(array $post, string $name): string
    {
        $value = $post[$name] ?? '';
        if (!is_string($value)) {
            throw new LocalizedException(__('The renewal form contains an invalid value.'));
        }
        return trim($value);
    }
}
