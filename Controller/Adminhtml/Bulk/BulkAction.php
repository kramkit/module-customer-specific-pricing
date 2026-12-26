<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Controller\Adminhtml\Bulk;

use KramKit\CustomerSpecificPricing\Model\Agreement\BulkRenewalWorkflow;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;

abstract class BulkAction extends Action
{
    public const ADMIN_RESOURCE = BulkRenewalWorkflow::BULK_RESOURCE;

    public function __construct(Context $context, protected readonly BulkRenewalWorkflow $workflow)
    {
        parent::__construct($context);
    }

    protected function _isAllowed(): bool
    {
        return $this->workflow->isAllowed();
    }
}
