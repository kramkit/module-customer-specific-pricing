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

class View implements HttpPostActionInterface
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
        $product = $this->request->getParam('product');
        $variant = $this->request->getParam('variant');
        $qty = $this->request->getParam('qty', '1');
        if (!$this->formKey->validate($this->request)
            || !is_string($product) || !preg_match('/\A[1-9][0-9]{0,9}\z/', $product)
            || ($variant !== null && (!is_string($variant) || !preg_match('/\A[1-9][0-9]{0,9}\z/', $variant)))
            || !is_string($qty) || !preg_match('/\A[0-9]{1,8}(?:\.[0-9]{1,4})?\z/', $qty) || (float)$qty <= 0
        ) {
            return $result->setData(['message' => null]);
        }
        try {
            $message = $this->pricing->forCurrentBuyer((int)$product, (float)$qty, $variant === null ? null : (int)$variant);
        } catch (NoSuchEntityException) {
            $message = null;
        }
        return $result->setData(['message' => $message]);
    }
}
