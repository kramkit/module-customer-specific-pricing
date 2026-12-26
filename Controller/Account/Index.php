<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Controller\Account;

use KramKit\CustomerSpecificPricing\Block\Account\MyPrices;
use KramKit\CustomerSpecificPricing\Model\Config;
use KramKit\CustomerSpecificPricing\Model\PriceBook\Book;
use KramKit\CustomerSpecificPricing\Model\QuickOrder\Retry;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Request\Http as Request;
use Magento\Framework\App\Response\Http as Response;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NotFoundException;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;
use Magento\Store\Model\StoreManagerInterface;

class Index implements HttpGetActionInterface
{
    private const PRIVATE_HEADERS = [
        'Cache-Control' => 'private, no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex, nofollow',
    ];

    public function __construct(
        private readonly Config $config,
        private readonly StoreManagerInterface $stores,
        private readonly Session $customerSession,
        private readonly Request $request,
        private readonly Response $response,
        private readonly PageFactory $pages,
        private readonly Book $book,
        private readonly Retry $retry
    ) {
    }

    public function execute(): Page|Response
    {
        $storeId = (int)$this->stores->getStore()->getId();
        if (!$this->config->isPriceBookEnabled($storeId)) {
            throw new NotFoundException(__('Page not found.'));
        }

        if (!$this->customerSession->authenticate()) {
            foreach (self::PRIVATE_HEADERS as $name => $value) {
                $this->response->setHeader($name, $value, true);
            }
            return $this->response;
        }

        $page = $this->pages->create();
        foreach (self::PRIVATE_HEADERS as $name => $value) {
            $page->setHeader($name, $value, true);
        }

        // Resolve page configuration before retaining the block. Theme layout updates can rebuild it.
        $page->getConfig()->getTitle()->set(__('My Prices'));
        $view = $page->getLayout()->getBlock('kramkit.customer.my.prices');
        if (!$view instanceof MyPrices) {
            throw new NotFoundException(__('Page not found.'));
        }

        $customerId = (int)$this->customerSession->getCustomerId();
        $sku = $this->request->getQueryValue('sku', '');
        $quantity = $this->request->getQueryValue('qty', '1');
        $cursor = $this->request->getQueryValue('after', '0');
        try {
            if (!is_string($sku) || !is_string($quantity) || !is_string($cursor)
                || !preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/', $cursor)
                || (float)$cursor > 4294967295
            ) {
                throw new LocalizedException(__('The price filters are invalid.'));
            }

            $after = (int)$cursor;
            $book = $this->book->page($customerId, $quantity, $sku, $after);
            $view->setBook($book, $sku, $after);
        } catch (LocalizedException) {
            $view->setQueryError();
            $page->setHttpResponseCode(400);
            return $page;
        }

        if ($customerId > 0 && $this->config->isQuickOrderEnabled($storeId)) {
            $view->setRetrySheet($this->retry->take($customerId, $storeId));
        }

        return $page;
    }
}
