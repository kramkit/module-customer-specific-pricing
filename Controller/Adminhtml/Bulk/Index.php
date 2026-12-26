<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Controller\Adminhtml\Bulk;

use KramKit\CustomerSpecificPricing\Model\Agreement\BulkRenewalWorkflow;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;

class Index extends BulkAction implements HttpGetActionInterface
{
    public function __construct(
        Context $context,
        BulkRenewalWorkflow $workflow,
        private readonly PageFactory $pageFactory
    ) {
        parent::__construct($context, $workflow);
    }

    public function execute(): Page
    {
        $page = $this->pageFactory->create();
        $page->setActiveMenu(self::ADMIN_RESOURCE);
        $page->getConfig()->getTitle()->prepend(__('Bulk Price Renewals'));
        return $page;
    }
}
