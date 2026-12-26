<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Block\Adminhtml;

use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Agreement\Renew;
use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Expiry\Index;
use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Pricelist\Index as PriceListIndex;
use KramKit\CustomerSpecificPricing\Model\Agreement\BulkRenewalWorkflow;
use KramKit\CustomerSpecificPricing\Model\Agreement\ExpirationQueue;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Psr\Log\LoggerInterface;

class Expiry extends Template
{
    public const WINDOWS = [7, 30, 90];

    private ?array $websites = null;
    private ?array $viewData = null;

    public function __construct(
        Context $context,
        private readonly ExpirationQueue $queue,
        private readonly LoggerInterface $logger,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function getWebsiteOptions(): array
    {
        if ($this->websites === null) {
            $this->websites = [];
            foreach ($this->_storeManager->getWebsites() as $website) {
                $id = (int) $website->getId();
                if ($id > 0) {
                    $this->websites[$id] = (string) $website->getName();
                }
            }
        }
        return $this->websites;
    }

    public function getTypeOptions(): array
    {
        $types = [
            'all' => __('All price types'),
            'manual' => __('Manual agreements'),
            'external' => __('Externally managed agreements')
        ];
        if ($this->_authorization->isAllowed(PriceListIndex::ADMIN_RESOURCE)) {
            $types['shared'] = __('Shared price list rows');
        }
        return $types;
    }

    public function canManage(): bool
    {
        return $this->_authorization->isAllowed(Renew::ADMIN_RESOURCE);
    }

    public function canManageBulk(): bool
    {
        return $this->canManage() && $this->_authorization->isAllowed(BulkRenewalWorkflow::BULK_RESOURCE);
    }

    public function getViewData(): array
    {
        if ($this->viewData !== null) {
            return $this->viewData;
        }

        $websites = $this->getWebsiteOptions();
        $defaultWebsite = array_key_first($websites);
        $types = $this->getTypeOptions();
        $request = $this->getRequest();
        $website = $request->getParam('website_id', '');
        $websiteId = $website === '' ? $defaultWebsite : $this->positiveInteger($website);
        $days = $this->positiveInteger($request->getParam('days', 30));
        $type = $request->getParam('type', 'all');
        $page = $this->positiveInteger($request->getParam('page', 1));
        $validWebsite = $websiteId !== null && isset($websites[$websiteId]);
        $validDays = in_array($days, self::WINDOWS, true);
        $validType = is_string($type) && isset($types[$type]);
        $data = [
            'filters' => [
                'website_id' => $validWebsite ? $websiteId : $defaultWebsite,
                'days' => $validDays ? $days : 30,
                'type' => $validType ? $type : 'all'
            ],
            'report' => null,
            'error' => null
        ];

        if ($defaultWebsite === null) {
            $data['error'] = __('No websites are available for price expirations.');
        } elseif (!$validWebsite || !$validDays || !$validType || $page === null) {
            $data['error'] = __('Select an available website, expiry window and price type, then apply the filters again.');
        } else {
            try {
                $data['report'] = $this->queue->page($websiteId, $days, $type, $page, isset($types['shared']));
            } catch (\Throwable $exception) {
                $this->logger->critical($exception);
                $data['error'] = __('Price expirations could not be loaded. Refresh the page or check the application logs.');
            }
        }

        return $this->viewData = $data;
    }

    public function getPageUrl(int $page): string
    {
        return $this->getUrl(Index::ROUTE, ['_query' => $this->getViewData()['filters'] + ['page' => $page]]);
    }

    public function getWorkbenchUrl(): string
    {
        $filters = $this->getViewData()['filters'];
        return $this->getUrl('customerpricing/agreement/index', ['_query' => [
            'website_id' => $filters['website_id'],
            'expires_within' => $filters['days']
        ]]);
    }

    private function positiveInteger(mixed $value): ?int
    {
        if (!is_int($value) && !is_string($value)) {
            return null;
        }
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $number === false ? null : $number;
    }
}
