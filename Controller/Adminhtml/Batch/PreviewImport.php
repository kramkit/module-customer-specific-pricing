<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Controller\Adminhtml\Batch;

class PreviewImport extends PostAction
{
    protected function executeOperation(): array
    {
        $this->workflow->previewImport($this->getRequest()->getFiles('csv'));
        return [];
    }
}
