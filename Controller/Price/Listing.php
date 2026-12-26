<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Controller\Price;

use KramKit\CustomerSpecificPricing\Model\Pricing\ProductPrice;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Exception\NoSuchEntityException;

class Listing implements HttpPostActionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly Validator $formKey,
        private readonly JsonFactory $results,
        private readonly ProductPrice $pricing
    ) {
    }

    public function execute(): Json
    {
        $result = $this->results->create();
        $result->setHeader('Cache-Control', 'private, no-store, no-cache, must-revalidate', true);
        $result->setHeader('Pragma', 'no-cache', true);
        $input = $this->request->getParam('products');
        $messages = [];
        if ($this->formKey->validate($this->request) && is_string($input) && strlen($input) <= 549
            && preg_match('/\A[1-9][0-9]{0,9}(?:,[1-9][0-9]{0,9}){0,49}\z/', $input)
        ) {
            $ids = array_map('intval', explode(',', $input));
            if ($ids === array_unique($ids)) {
                try {
                    $messages = $this->pricing->listing($ids);
                } catch (NoSuchEntityException) {
                    // A deleted product or account must not expose a stale result.
                }
            }
        }
        return $result->setData(['messages' => (object)$messages]);
    }
}
