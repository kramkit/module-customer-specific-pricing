<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Controller\Adminhtml\Pricelist;

use KramKit\CustomerSpecificPricing\Block\Adminhtml\PriceList;
use KramKit\CustomerSpecificPricing\Model\PriceList\Forecast as DemandForecast;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Result\PageFactory;
use Magento\Sales\Controller\Adminhtml\Order;
use Psr\Log\LoggerInterface;

class Forecast extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_CustomerSpecificPricing::view';
    public const ORDER_RESOURCE = Order::ADMIN_RESOURCE;
    public const HISTORY_WINDOWS = [7, 30, 90];
    public const DEFAULT_DAYS = 30;
    public const MAX_CSV_BYTES = 32768;

    public function __construct(
        Context $context,
        private readonly DemandForecast $forecast,
        private readonly PageFactory $pageFactory,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    protected function _isAllowed()
    {
        return $this->_authorization->isAllowed(Index::ADMIN_RESOURCE) && parent::_isAllowed();
    }

    public function execute(): ResultInterface
    {
        $request = $this->getRequest();
        $formKey = $request->getPostValue('form_key');
        if (!$request->isPost() || !is_string($formKey) || $formKey === ''
            || $formKey !== $request->getParam('form_key') || !$this->_formKeyValidator->validate($request)
        ) {
            $this->messageManager->addErrorMessage(__('Invalid form key. Refresh the page and try again.'));
            return $this->resultRedirectFactory->create()->setPath('*/*/index');
        }
        if ((int) ($this->_auth->getUser()?->getId() ?? 0) <= 0) {
            $this->messageManager->addErrorMessage(__('Sign in to the Admin again to preview demand impact.'));
            return $this->resultRedirectFactory->create()->setPath('*/*/index');
        }

        $return = [];
        try {
            $listId = $this->getId('list_id');
            $return = ['list_id' => $listId];
            $snapshot = $this->getField('snapshot');
            if (!preg_match('/\A[a-f0-9]{64}\z/', $snapshot)) {
                throw new LocalizedException(__('Refresh the price list revision before previewing demand impact.'));
            }
            $storeId = $this->getId('store_id');
            $mode = $this->getField('mode');
            if (!in_array($mode, ['sample', 'history'], true)) {
                throw new LocalizedException(__('Choose sample demand or recent orders.'));
            }
            if ($mode === 'history' && !$this->_authorization->isAllowed(self::ORDER_RESOURCE)) {
                throw new LocalizedException(__('You need permission to view orders to use recent orders.'));
            }
            $days = $this->getField('days', (string) self::DEFAULT_DAYS);
            if (!in_array($days, array_map('strval', self::HISTORY_WINDOWS), true)) {
                throw new LocalizedException(__('Choose the last 7, 30, or 90 days.'));
            }

            $csv = $mode === 'sample' ? $this->getField('csv') : '';
            if ($mode === 'sample' && (strlen($csv) > self::MAX_CSV_BYTES || trim($csv) === ''
                || !mb_check_encoding($csv, 'UTF-8'))
            ) {
                throw new LocalizedException(__('Enter sample demand as UTF-8 CSV up to 32 KiB.'));
            }
            $result = $this->forecast->run($listId, $snapshot, $storeId, $mode, (int) $days, $csv);

            $page = $this->pageFactory->create();
            $page->addHandle(Index::LAYOUT_HANDLE);
            $page->setActiveMenu(Index::ADMIN_RESOURCE);
            $page->getConfig()->getTitle()->prepend(__('Shared Price Lists'));
            $page->setHeader('Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0', true);
            $block = $page->getLayout()->getBlock(PriceList::BLOCK_NAME);
            if ($block instanceof PriceList) {
                $block->setForecast(
                    $listId,
                    $snapshot,
                    ['store_id' => $storeId, 'mode' => $mode, 'days' => (int) $days, 'csv' => $csv],
                    $result
                );
                return $page;
            }
            $this->messageManager->addErrorMessage(__('The demand impact could not be displayed. Open the revision and try again.'));
        } catch (LocalizedException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
        } catch (\Throwable $exception) {
            $this->logger->critical($exception);
            $this->messageManager->addErrorMessage(__('Demand impact could not be previewed. Try again or check the application logs.'));
        }
        return $this->resultRedirectFactory->create()->setPath('*/*/index', $return);
    }

    private function getField(string $field, string $default = ''): string
    {
        $value = $this->getRequest()->getPostValue($field, $default);
        if (!is_string($value)) {
            throw new LocalizedException(__('The demand impact form contains an invalid value.'));
        }
        return $value;
    }

    private function getId(string $field): int
    {
        $value = $this->getField($field);
        if (!preg_match('/\A[1-9][0-9]{0,9}\z/', $value) || (int) $value > 4294967295) {
            throw new LocalizedException(__('Choose a valid price list revision and store view.'));
        }
        return (int) $value;
    }
}
