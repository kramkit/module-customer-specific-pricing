<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Controller\Adminhtml\Pricelist;

use KramKit\CustomerSpecificPricing\Block\Adminhtml\PriceList;
use KramKit\CustomerSpecificPricing\Model\PriceList\Manager;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Redirect;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Result\PageFactory;
use Psr\Log\LoggerInterface;

class Submit extends PostAction
{
    public const ADMIN_RESOURCE = 'KramKit_CustomerSpecificPricing::lists_edit';
    private const DRAFT_FIELD_LIMITS = [
        'website_id' => 10,
        'previous_id' => 10,
        'code' => 32,
        'name' => 320,
        'currency_code' => 3,
        'customer_ids' => 6500,
        'csv' => 1048576
    ];

    public function __construct(
        Context $context,
        Manager $manager,
        LoggerInterface $logger,
        private readonly PageFactory $pageFactory
    ) {
        parent::__construct($context, $manager, $logger);
    }

    protected function save(int $actorId): int
    {
        if ($this->getField('confirm') !== '1') {
            throw new LocalizedException(__('Confirm the price list submission for review.'));
        }
        $input = [
            'website_id' => $this->getId('website_id'),
            'previous_id' => $this->getId('previous_id', 0),
            'code' => trim($this->getField('code')),
            'name' => trim($this->getField('name')),
            'currency_code' => trim($this->getField('currency_code')),
            'customer_ids' => $this->getCustomerIds(),
            'csv' => $this->getField('csv')
        ];
        $listId = $this->manager->submit($input, $actorId);
        $this->messageManager->addSuccessMessage(__('Price list revision #%1 was submitted for review.', $listId));
        return $listId;
    }

    protected function validationFailure(Redirect $redirect): ResultInterface
    {
        $draft = [];
        foreach (self::DRAFT_FIELD_LIMITS as $field => $limit) {
            $value = $this->getRequest()->getPostValue($field, '');
            $draft[$field] = is_string($value) && strlen($value) <= $limit ? $value : '';
        }

        $page = $this->pageFactory->create();
        $page->addHandle(Index::LAYOUT_HANDLE);
        $page->setActiveMenu(Index::ADMIN_RESOURCE);
        $page->getConfig()->getTitle()->prepend(__('Shared Price Lists'));
        $block = $page->getLayout()->getBlock(PriceList::BLOCK_NAME);
        if (!$block instanceof PriceList) {
            return $redirect->setPath('*/*/index');
        }
        $block->setData('submission', $draft);
        return $page;
    }

    private function getCustomerIds(): array
    {
        $members = $this->getField('customer_ids');
        if (strlen($members) > self::DRAFT_FIELD_LIMITS['customer_ids']) {
            throw new LocalizedException(__('Enter up to 500 customer IDs separated by commas.'));
        }
        $values = explode(',', $members);
        if (count($values) > 500) {
            throw new LocalizedException(__('Enter up to 500 customer IDs separated by commas.'));
        }
        $ids = [];
        foreach ($values as $value) {
            $id = filter_var(trim($value), FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1, 'max_range' => 4294967295]
            ]);
            if ($id === false) {
                throw new LocalizedException(__('Enter valid customer IDs separated by commas.'));
            }
            $ids[] = $id;
        }
        return $ids;
    }
}
