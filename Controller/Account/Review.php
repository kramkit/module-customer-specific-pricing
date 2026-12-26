<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Controller\Account;

use KramKit\CustomerSpecificPricing\Block\Account\MyPrices;
use KramKit\CustomerSpecificPricing\Model\Config;
use KramKit\CustomerSpecificPricing\Model\QuickOrder\Order;
use KramKit\CustomerSpecificPricing\Model\QuickOrder\Sheet;
use KramKit\CustomerSpecificPricing\Model\QuickOrder\Submission;
use Magento\Customer\Model\Session;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\AbstractResult;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;
use Magento\Store\Model\StoreManagerInterface;

class Review implements CsrfAwareActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly Config $config,
        private readonly StoreManagerInterface $stores,
        private readonly Session $session,
        private readonly Submission $submission,
        private readonly Sheet $sheet,
        private readonly Order $order,
        private readonly RawFactory $raw,
        private readonly PageFactory $pages
    ) {
    }

    public function execute(): Page|Raw
    {
        if (!$this->request->isPost()) {
            return $this->error(405, __('Use the quick order form to review your items.'))
                ->setHeader('Allow', 'POST', true);
        }
        if (!$this->submission->hasValidFormKey($this->request)) {
            return $this->error(403, __('Refresh the page and try again.'));
        }
        if (!$this->config->isQuickOrderEnabled((int)$this->stores->getStore()->getId())) {
            return $this->error(404, __('Page not found.'));
        }
        $customerId = (int)$this->session->getCustomerId();
        if (!$this->session->isLoggedIn() || $customerId < 1) {
            return $this->error(401, __('Sign in as a customer to review your quick order.'));
        }

        $page = $this->pages->create();
        $this->setPrivateHeaders($page);
        $page->getConfig()->getTitle()->set(__('Review Quick Order'));
        $view = $page->getLayout()->getBlock('kramkit.customer.quick.order');
        if (!$view instanceof MyPrices) {
            return $this->error(404, __('Page not found.'));
        }

        $sheet = '';
        try {
            $sheet = $this->submission->sheet($this->request);
            $lines = $this->sheet->parse($sheet);
        } catch (LocalizedException $exception) {
            $editable = strlen($sheet) <= Sheet::MAX_BYTES && mb_check_encoding($sheet, 'UTF-8') ? $sheet : '';
            $view->setReview([], $editable, '', $exception->getMessage());
            return $page->setHttpResponseCode(400);
        }

        try {
            $result = $this->order->review($customerId, $lines);
        } catch (\Throwable) {
            $view->setReview([], $sheet, '', (string)__('Unable to review your quick order. Please try again later.'));
            return $page->setHttpResponseCode(500);
        }
        $view->setReview($result['review'], $sheet, $result['token'], '');
        return $page;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        // The action returns a private 405 for all other HTTP methods.
        return $request instanceof Http && (!$request->isPost() || $this->submission->hasValidFormKey($request));
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return new InvalidRequestException($this->error(403, __('Refresh the page and try again.')));
    }

    private function error(int $status, Phrase $message): Raw
    {
        $result = $this->raw->create();
        $this->setPrivateHeaders($result);
        return $result->setHttpResponseCode($status)
            ->setHeader('Content-Type', 'text/plain; charset=UTF-8', true)
            ->setContents((string)$message);
    }

    private function setPrivateHeaders(AbstractResult $result): void
    {
        $result->setHeader('Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0', true)
            ->setHeader('Pragma', 'no-cache', true)
            ->setHeader('Referrer-Policy', 'no-referrer', true)
            ->setHeader('X-Robots-Tag', 'noindex, nofollow', true)
            ->setHeader('X-Content-Type-Options', 'nosniff', true);
    }
}
