<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Controller\Account;

use KramKit\CustomerSpecificPricing\Model\PriceBook\Book;
use KramKit\CustomerSpecificPricing\Model\PriceBook\Csv;
use Magento\Customer\Model\Session;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Exception\LocalizedException;

class Export implements CsrfAwareActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly Session $session,
        private readonly Validator $formKey,
        private readonly RawFactory $results,
        private readonly Book $book,
        private readonly Csv $csv
    ) {
    }

    public function execute(): Raw
    {
        if (!$this->request->isPost()) {
            return $this->error(405, (string)__('Use the download form to request your prices.'))
                ->setHeader('Allow', 'POST', true);
        }
        if (!$this->validFormKey($this->request)) {
            return $this->error(403, (string)__('Refresh the page and try again.'));
        }
        if (!$this->session->isLoggedIn() || (int)$this->session->getCustomerId() < 1) {
            return $this->error(401, (string)__('Sign in as a customer to download your prices.'));
        }
        $qty = $this->request->getPostValue('qty', '1');
        $sku = $this->request->getPostValue('sku', '');
        $after = $this->request->getPostValue('after', '0');
        $scope = $this->request->getPostValue('scope', 'page');
        if (!is_string($qty) || !is_string($sku) || !is_string($after)
            || !is_string($scope) || !in_array($scope, ['page', 'all'], true)
            || !preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/', $after) || (float)$after > 4294967295
        ) {
            return $this->error(400, (string)__('Enter valid price download options.'));
        }
        try {
            $page = $scope === 'all'
                ? $this->book->download((int)$this->session->getCustomerId(), $qty, $sku)
                : $this->book->page((int)$this->session->getCustomerId(), $qty, $sku, (int)$after, 20);
            $contents = $this->csv->render($page);
        } catch (LocalizedException) {
            if ($scope === 'all') {
                return $this->error(400, (string)__(
                    'To export a large price book, download one page at a time or filter by exact SKU.'
                ));
            }
            return $this->error(400, (string)__('Your prices are unavailable for these download options.'));
        } catch (\Throwable) {
            return $this->error(500, (string)__('Unable to download your prices. Please try again later.'));
        }
        return $this->result()
            ->setHeader('Content-Type', 'text/csv; charset=UTF-8', true)
            ->setHeader('Content-Disposition', 'attachment; filename="my-prices.csv"', true)
            ->setContents($contents);
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        // Let execute return a private 405 for other HTTP methods.
        return $request instanceof Http && (!$request->isPost() || $this->validFormKey($request));
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return new InvalidRequestException($this->error(403, (string)__('Refresh the page and try again.')));
    }

    private function validFormKey(Http $request): bool
    {
        $key = $request->getPostValue('form_key');
        return is_string($key) && $key !== '' && $request->getParam('form_key') === $key
            && $this->formKey->validate($request);
    }

    private function result(): Raw
    {
        return $this->results->create()
            ->setHeader('Cache-Control', 'private, no-store, no-cache, must-revalidate', true)
            ->setHeader('Pragma', 'no-cache', true)
            ->setHeader('Expires', '0', true)
            ->setHeader('X-Content-Type-Options', 'nosniff', true);
    }

    private function error(int $status, string $message): Raw
    {
        return $this->result()->setHttpResponseCode($status)
            ->setHeader('Content-Type', 'text/plain; charset=UTF-8', true)->setContents($message);
    }
}
