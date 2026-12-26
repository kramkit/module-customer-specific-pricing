<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Block\Adminhtml;

use KramKit\CustomerSpecificPricing\Model\Agreement\BulkRenewalWorkflow;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Phrase;

class BulkRenewal extends Template
{
    public function __construct(
        Context $context,
        private readonly BulkRenewalWorkflow $workflow,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function getReview(): ?array
    {
        return $this->workflow->getReview();
    }

    public function getDraft(): array
    {
        return $this->workflow->getDraft();
    }

    public function canApproveIncrease(): bool
    {
        return $this->workflow->canApproveIncrease();
    }

    public function formatPrice(string $type, string $value, string $currency): Phrase
    {
        return $type === 'percent' ? __('%1% off regular price', $value) : __('%1 %2', $value, $currency);
    }
}
