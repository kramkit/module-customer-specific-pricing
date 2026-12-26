<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Controller\Account;

use KramKit\CustomerSpecificPricing\Block\Account\Variants as VariantsView;
use KramKit\CustomerSpecificPricing\Model\Config;
use KramKit\CustomerSpecificPricing\Model\PriceBook\Variants as VariantBook;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Request\Http as Request;
use Magento\Framework\App\Response\Http as Response;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NotFoundException;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;
use Magento\Store\Model\StoreManagerInterface;

class Variants implements HttpGetActionInterface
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
        private readonly Session $session,
        private readonly Request $request,
        private readonly Response $response,
        private readonly PageFactory $pages,
        private readonly VariantBook $variants
    ) {
    }

    public function execute(): Page|Response
    {
        if (!$this->config->isQuickOrderEnabled((int)$this->stores->getStore()->getId())) {
            throw new NotFoundException(__('Page not found.'));
        }
        if (!$this->session->authenticate()) {
            $this->setPrivateHeaders($this->response);
            return $this->response;
        }

        $page = $this->pages->create();
        $this->setPrivateHeaders($page);
        // Resolve page configuration before retaining the block. Theme layout updates can rebuild it.
        $page->getConfig()->getTitle()->set(__('Find variants'));
        $view = $page->getLayout()->getBlock('kramkit.customer.variants');
        if (!$view instanceof VariantsView) {
            throw new NotFoundException(__('Page not found.'));
        }

        $parentSku = $this->request->getQueryValue('parent_sku', '');
        $variantSku = $this->request->getQueryValue('variant_sku', '');
        $quantity = $this->request->getQueryValue('qty', '1');
        $cursor = $this->request->getQueryValue('after', '0');
        if (!is_string($parentSku) || !is_string($variantSku) || !is_string($quantity) || !is_string($cursor)
            || !preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/', $cursor) || (float)$cursor > 4294967295
        ) {
            $view->setQueryError();
            return $page->setHttpResponseCode(400);
        }
        if ($parentSku === '') {
            return $page;
        }

        try {
            $after = (int)$cursor;
            $book = $this->variants->page((int)$this->session->getCustomerId(), $parentSku, $quantity, $after, $variantSku);
            $view->setBook($book, $parentSku, $after);
            $view->setVariantSku($variantSku);
        } catch (LocalizedException) {
            $view->setQueryError();
            $page->setHttpResponseCode(400);
        }
        return $page;
    }

    private function setPrivateHeaders(Page|Response $result): void
    {
        foreach (self::PRIVATE_HEADERS as $name => $value) {
            $result->setHeader($name, $value, true);
        }
    }
}
