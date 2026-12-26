<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Controller\Adminhtml\Pricelist;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\PageFactory;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_CustomerSpecificPricing::lists';
    public const LAYOUT_HANDLE = 'customerpricing_pricelist_index';

    public function __construct(Context $context, private readonly PageFactory $pageFactory)
    {
        parent::__construct($context);
    }

    public function execute()
    {
        $page = $this->pageFactory->create();
        $page->setActiveMenu(self::ADMIN_RESOURCE);
        $page->getConfig()->getTitle()->prepend(__('Shared Price Lists'));
        return $page;
    }
}
