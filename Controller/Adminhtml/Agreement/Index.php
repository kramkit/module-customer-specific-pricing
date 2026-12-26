<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Controller\Adminhtml\Agreement;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\PageFactory;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_CustomerSpecificPricing::view';

    public function __construct(Context $context, private readonly PageFactory $pageFactory)
    {
        parent::__construct($context);
    }

    public function execute()
    {
        $page = $this->pageFactory->create();
        $page->setActiveMenu('KramKit_CustomerSpecificPricing::agreements');
        $page->addBreadcrumb(__('Catalog'), __('Catalog'));
        $page->addBreadcrumb(__('Customer-Specific Pricing'), __('Customer-Specific Pricing'));
        $page->getConfig()->getTitle()->prepend(__('Customer-Specific Pricing'));
        return $page;
    }
}
