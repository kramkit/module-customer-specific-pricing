<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Controller\Adminhtml\Batch;

class PreviewUndo extends PostAction
{
    protected function executeOperation(): array
    {
        $batchId = $this->getRequest()->getPostValue('batch_id');
        $this->workflow->previewUndo($batchId);
        return ['batch_id' => $batchId];
    }
}
