<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Controller\Adminhtml\Batch;

class ApplyImport extends PostAction
{
    protected function executeOperation(): array
    {
        $request = $this->getRequest();
        $result = $this->workflow->applyImport(
            $request->getFiles('csv'),
            $request->getPostValue('token'),
            $request->getPostValue('confirm')
        );
        $this->messageManager->addSuccessMessage(
            __('Imported %1 agreements in batch %2.', $result['count'], $result['batch_id'])
        );
        return ['batch_id' => $result['batch_id']];
    }
}
