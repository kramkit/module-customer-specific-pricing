<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Controller\Adminhtml\Expiry;

use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Agreement\Index as AgreementIndex;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = AgreementIndex::ADMIN_RESOURCE;
    public const MENU_ID = 'KramKit_CustomerSpecificPricing::expiry';
    public const ROUTE = 'customerpricing/expiry/index';

    public function __construct(Context $context, private readonly PageFactory $pageFactory)
    {
        parent::__construct($context);
    }

    public function execute(): Page
    {
        $page = $this->pageFactory->create();
        $page->setActiveMenu(self::MENU_ID);
        $page->getConfig()->getTitle()->prepend(__('Price Expirations'));
        return $page;
    }
}
