<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Controller\Adminhtml\Bulk;

class Review extends PostAction
{
    protected function executeOperation(): void
    {
        $request = $this->getRequest();
        $this->workflow->preview(
            $request->getPostValue('agreement_ids'),
            $request->getPostValue('ends_at'),
            $request->getPostValue('adjustment')
        );
    }
}
