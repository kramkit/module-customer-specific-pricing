<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Controller\Adminhtml\Pricelist;

use Magento\Framework\Exception\LocalizedException;

class Decide extends PostAction
{
    public const ADMIN_RESOURCE = 'KramKit_CustomerSpecificPricing::lists_publish';
    private ?int $listId = null;

    protected function save(int $actorId): int
    {
        $this->listId = $this->getId('list_id');
        $action = $this->getField('decision');
        $snapshot = $this->getField('snapshot');
        if (!in_array($action, ['publish', 'reject', 'retire'], true)
            || $this->getField('confirm') !== '1' || $snapshot === ''
        ) {
            throw new LocalizedException(__('Review the price list revision and confirm the decision.'));
        }

        $detail = $this->manager->detail($this->listId);
        if (!hash_equals($detail['snapshot'], $snapshot)) {
            throw new LocalizedException(__('This revision changed after you opened it. Review it again before continuing.'));
        }
        if ($action !== 'retire' && (int) $detail['created_by'] === $actorId) {
            throw new LocalizedException(__('Another administrator must review this price list revision.'));
        }
        $approveIncrease = $action === 'publish' && $this->getField('approve_increase') === '1';
        if ($action === 'publish' && !$approveIncrease
            && ($detail['changes']['higher_rows'] > 0 || $detail['changes']['removed_customers'])
        ) {
            throw new LocalizedException(__('Confirm the price increases or removals before publishing this revision.'));
        }
        $this->manager->decide($this->listId, $action, $actorId, $snapshot, $approveIncrease);
        $message = match ($action) {
            'publish' => __('Price list revision #%1 was published.', $this->listId),
            'reject' => __('Price list revision #%1 was rejected.', $this->listId),
            'retire' => __('Price list revision #%1 was retired.', $this->listId)
        };
        $this->messageManager->addSuccessMessage($message);
        return $this->listId;
    }

    protected function getReturnParams(): array
    {
        return $this->listId === null ? [] : ['list_id' => $this->listId];
    }
}
