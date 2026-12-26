<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Controller\Adminhtml\Bulk;

class Apply extends PostAction
{
    protected function executeOperation(): void
    {
        $request = $this->getRequest();
        $successors = $this->workflow->apply(
            $request->getPostValue('review_token'),
            $request->getPostValue('confirm'),
            $request->getPostValue('approve_increase')
        );
        $this->messageManager->addSuccessMessage(__('Scheduled %1 agreement renewals.', count($successors)));
    }
}
