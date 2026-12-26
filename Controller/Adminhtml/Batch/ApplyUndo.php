<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Controller\Adminhtml\Batch;

class ApplyUndo extends PostAction
{
    protected function executeOperation(): array
    {
        $request = $this->getRequest();
        $result = $this->workflow->applyUndo($request->getPostValue('token'), $request->getPostValue('confirm'));
        $this->messageManager->addSuccessMessage(
            __('Revoked %1 agreements in batch %2.', $result['count'], $result['batch_id'])
        );
        return ['batch_id' => $result['batch_id']];
    }
}
