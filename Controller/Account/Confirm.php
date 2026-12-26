<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Controller\Account;

use KramKit\CustomerSpecificPricing\Model\Config;
use KramKit\CustomerSpecificPricing\Model\QuickOrder\Order;
use KramKit\CustomerSpecificPricing\Model\QuickOrder\Submission;
use Magento\Customer\Model\Session;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\AbstractResult;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Phrase;
use Magento\Store\Model\StoreManagerInterface;

class Confirm implements CsrfAwareActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly Config $config,
        private readonly StoreManagerInterface $stores,
        private readonly Session $session,
        private readonly Submission $submission,
        private readonly Order $order,
        private readonly RawFactory $raw,
        private readonly RedirectFactory $redirects,
        private readonly ManagerInterface $messages
    ) {
    }

    public function execute(): Redirect|Raw
    {
        if (!$this->request->isPost()) {
            return $this->error(405, __('Use the quick order confirmation form to add your items to the cart.'))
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
            return $this->error(401, __('Sign in as a customer to confirm your quick order.'));
        }

        $token = $this->submission->token($this->request);
        if ($token === null) {
            return $this->reviewAgain();
        }
        try {
            $this->order->confirm($customerId, $token);
        } catch (\Throwable) {
            return $this->reviewAgain();
        }

        $this->messages->addSuccessMessage(__('Your quick order items were added to your cart.'));
        return $this->redirect('checkout/cart/index');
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

    private function reviewAgain(): Redirect
    {
        $this->messages->addErrorMessage(__(
            'Prices, quantities, stock or your cart may have changed. Review your quick order again.'
        ));
        return $this->redirect('kramkitpricing/account/index');
    }

    private function redirect(string $path): Redirect
    {
        $result = $this->redirects->create();
        $this->setPrivateHeaders($result);
        return $result->setHttpResponseCode(303)->setPath($path);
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
