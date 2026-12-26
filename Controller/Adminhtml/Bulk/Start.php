<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Controller\Adminhtml\Bulk;

class Start extends PostAction
{
    protected function executeOperation(): void
    {
        $this->workflow->startDraft($this->getRequest()->getPostValue('agreement_ids'));
    }
}
