<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Block\Adminhtml;

use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Pricelist\Decide;
use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Pricelist\Forecast;
use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Pricelist\Index;
use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Pricelist\Submit;
use KramKit\CustomerSpecificPricing\Model\PriceList\Manager;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Backend\Model\Auth;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use Psr\Log\LoggerInterface;

class PriceList extends Template
{
    public const BLOCK_NAME = 'kramkit.customer.pricing.price.list';
    public const CSV_COLUMNS = ['sku', 'min_qty', 'price_type', 'price_value', 'starts_at', 'ends_at', 'reference'];
    private const PAGE_SIZE = 25;
    private const HISTORY_FILTERS = ['website_id', 'code', 'customer_id', 'sku', 'status'];
    private const STATUSES = ['pending', 'active', 'rejected', 'superseded', 'retired'];

    private ?array $websites = null;
    private ?array $history = null;
    private ?array $detail = null;
    private bool $loadedDetail = false;
    private bool $hasNextPage = false;
    private ?string $error = null;
    private ?array $impact = null;
    private ?array $forecast = null;

    public function __construct(
        Context $context,
        private readonly Manager $manager,
        private readonly Auth $auth,
        private readonly LoggerInterface $logger,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function getScreen(): string
    {
        if ($this->impact !== null || $this->forecast !== null) {
            return 'review';
        }
        if ($this->canSubmit() && ($this->hasData('submission') || $this->getRequest()->getParam('revise_id') !== null
            || $this->getRequest()->getParam('new') === '1')) {
            return 'editor';
        }
        return $this->getRequest()->getParam('list_id') === null ? 'history' : 'review';
    }

    public function canSubmit(): bool
    {
        return $this->_authorization->isAllowed(Index::ADMIN_RESOURCE)
            && $this->_authorization->isAllowed(Submit::ADMIN_RESOURCE);
    }

    public function canDecide(): bool
    {
        return $this->_authorization->isAllowed(Index::ADMIN_RESOURCE)
            && $this->_authorization->isAllowed(Decide::ADMIN_RESOURCE);
    }

    public function canViewAgreements(): bool
    {
        return $this->_authorization->isAllowed('KramKit_CustomerSpecificPricing::view');
    }

    public function canSimulate(array $detail): bool
    {
        return $detail['status'] === 'pending' && $detail['can_publish']
            && $this->_authorization->isAllowed(Index::ADMIN_RESOURCE) && $this->canViewAgreements();
    }

    public function setImpact(int $listId, string $snapshot, array $input, array $result): void
    {
        $this->impact = ['list_id' => $listId, 'snapshot' => $snapshot, 'input' => $input, 'result' => $result];
    }

    public function getImpact(array $detail): ?array
    {
        if ($this->impact === null || !$this->canSimulate($detail)
            || $this->impact['list_id'] !== (int) $detail['list_id']
            || !hash_equals($detail['snapshot'], $this->impact['snapshot'])
        ) {
            return null;
        }
        return $this->impact;
    }

    public function canForecastOrders(): bool
    {
        return $this->_authorization->isAllowed(Forecast::ORDER_RESOURCE);
    }

    public function setForecast(int $listId, string $snapshot, array $input, array $result): void
    {
        $this->forecast = ['list_id' => $listId, 'snapshot' => $snapshot, 'input' => $input, 'result' => $result];
    }

    public function getForecast(array $detail): ?array
    {
        if ($this->forecast === null || !$this->canSimulate($detail)
            || $this->forecast['list_id'] !== (int) $detail['list_id']
            || !hash_equals($detail['snapshot'], $this->forecast['snapshot'])
            || $this->forecast['input']['mode'] !== $this->forecast['result']['mode']
            || ($this->forecast['input']['mode'] === 'history' && !$this->canForecastOrders())
        ) {
            return null;
        }
        return $this->forecast;
    }

    public function getForecastAmount(string $currency, string $amount, bool $signed = false): Phrase
    {
        if ($signed && preg_match('/\A[0-9.]*[1-9]/', $amount)) {
            $amount = '+' . $amount;
        }
        return __('%1 %2', $currency, $amount);
    }

    public function getImpactStores(int $websiteId): array
    {
        $options = [];
        foreach ($this->_storeManager->getStores() as $store) {
            if ((int) $store->getWebsiteId() === $websiteId) {
                $options[(int) $store->getId()] = __('%1 (#%2)', $store->getName(), $store->getId());
            }
        }
        return $options;
    }

    public function getImpactSource(string $source): Phrase
    {
        return match ($source) {
            'this_list' => __('This price list'),
            'other' => __('Another price list or individual agreement'),
            default => __('Magento final price'),
        };
    }

    public function getImpactAmount(string $currency, float $amount, bool $signed = false): Phrase
    {
        return __('%1 %2', $currency, ($signed && $amount > 0 ? '+' : '') . number_format($amount, 4, '.', ''));
    }

    public function isSubmittingAdmin(array $detail): bool
    {
        return (int) $detail['created_by'] === (int) ($this->auth->getUser()?->getId() ?? 0);
    }

    public function needsIncreaseApproval(array $detail): bool
    {
        return $detail['changes']['higher_rows'] > 0 || $detail['changes']['removed_customers'] !== [];
    }

    public function getWebsiteOptions(): array
    {
        if ($this->websites === null) {
            $this->websites = [];
            foreach ($this->_storeManager->getWebsites() as $website) {
                $this->websites[(int) $website->getId()] = [
                    'name' => $website->getName(),
                    'currency' => $website->getBaseCurrencyCode()
                ];
            }
        }
        return $this->websites;
    }

    public function getWebsiteName(int $websiteId): Phrase|string
    {
        return $this->getWebsiteOptions()[$websiteId]['name'] ?? __('Website #%1', $websiteId);
    }

    public function getHistory(): array
    {
        if ($this->history !== null) {
            return $this->history;
        }
        $this->history = [];
        try {
            $filters = [];
            foreach (self::HISTORY_FILTERS as $name) {
                $value = $this->getRequest()->getParam($name, '');
                if (!is_string($value)) {
                    throw new LocalizedException(__('Choose valid price list history filters.'));
                }
                $filters[$name] = $value;
            }
            $websiteId = $this->parseId($filters['website_id']);
            $code = trim($filters['code']);
            if (($websiteId === null && $filters['website_id'] !== '')
                || ($code !== '' && !preg_match('/\A[a-z0-9][a-z0-9_-]{0,31}\z/', $code))) {
                throw new LocalizedException(__('Enter a valid website and exact list code.'));
            }
            $customerId = $this->parseId($filters['customer_id']);
            if ($customerId === null && $filters['customer_id'] !== '') {
                throw new LocalizedException(__('Enter a valid positive customer ID.'));
            }
            $status = $filters['status'];
            if ($status !== '' && !in_array($status, self::STATUSES, true)) {
                throw new LocalizedException(__('Choose a valid revision status.'));
            }
            $rows = $this->manager->search(
                $this->getPageNumber(),
                $websiteId,
                $code === '' ? null : $code,
                $customerId,
                $filters['sku'] === '' ? null : $filters['sku'],
                $status === '' ? null : $status
            );
            $this->hasNextPage = count($rows) > self::PAGE_SIZE;
            $this->history = array_slice($rows, 0, self::PAGE_SIZE);
        } catch (LocalizedException $exception) {
            $this->error = $exception->getMessage();
        } catch (\Throwable $exception) {
            $this->logger->critical($exception);
            $this->error = (string) __('Price list history could not be loaded. Refresh the page and try again.');
        }
        return $this->history;
    }

    public function getDetail(string $param = 'list_id'): ?array
    {
        if ($this->loadedDetail) {
            return $this->detail;
        }
        $this->loadedDetail = true;
        try {
            $listId = $this->forecast['list_id'] ?? $this->impact['list_id']
                ?? $this->parseId($this->getRequest()->getParam($param));
            if ($listId === null) {
                throw new LocalizedException(__('Select a valid price list revision.'));
            }
            $this->detail = $this->manager->detail($listId);
        } catch (LocalizedException $exception) {
            $this->error = $exception->getMessage();
        } catch (\Throwable $exception) {
            $this->logger->critical($exception);
            $this->error = (string) __('The price list revision could not be loaded. Refresh the page and try again.');
        }
        return $this->detail;
    }

    public function getDraft(): ?array
    {
        if ($this->hasData('submission')) {
            return $this->getData('submission');
        }
        if ($this->getRequest()->getParam('revise_id') === null) {
            return [
                'website_id' => '',
                'previous_id' => '0',
                'code' => '',
                'name' => '',
                'currency_code' => '',
                'customer_ids' => '',
                'csv' => implode(',', self::CSV_COLUMNS) . "\n"
            ];
        }
        $detail = $this->getDetail('revise_id');
        if ($detail === null) {
            return null;
        }
        if ($detail['status'] !== 'active') {
            $this->error = (string) __('Open the active revision to prepare its replacement.');
            return null;
        }

        $csv = fopen('php://temp', 'w+');
        if ($csv === false) {
            $this->error = (string) __('The active price rows could not be loaded into the editor.');
            return null;
        }
        try {
            fputcsv($csv, self::CSV_COLUMNS, escape: '');
            foreach ($detail['rows'] as $row) {
                $values = [];
                foreach (self::CSV_COLUMNS as $column) {
                    $values[] = $row[$column] ?? '';
                }
                fputcsv($csv, $values, escape: '');
            }
            rewind($csv);
            $terms = stream_get_contents($csv);
        } finally {
            fclose($csv);
        }
        if ($terms === false) {
            $this->error = (string) __('The active price rows could not be loaded into the editor.');
            return null;
        }
        return [
            'website_id' => (string) $detail['website_id'],
            'previous_id' => (string) $detail['list_id'],
            'code' => $detail['code'],
            'name' => $detail['name'],
            'currency_code' => $detail['currency_code'],
            'customer_ids' => implode(', ', $detail['customer_ids']),
            'csv' => $terms
        ];
    }

    public function getCsvExample(): string
    {
        return implode(',', self::CSV_COLUMNS) . "\nITEM-001,1,fixed,12.50,,,Standard break\n"
            . "ITEM-001,10,percent,8,,,Volume break";
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function getFilter(string $name): string
    {
        $value = $this->getRequest()->getParam($name, '');
        return is_string($value) ? $value : '';
    }

    public function getPageNumber(): int
    {
        $page = $this->getFilter('page');
        if (!ctype_digit($page)) {
            return 1;
        }
        return max(1, min(intdiv(PHP_INT_MAX, self::PAGE_SIZE), (int) $page));
    }

    public function hasNextPage(): bool
    {
        return $this->hasNextPage;
    }

    public function getPageUrl(int $page): string
    {
        $query = ['page' => $page];
        foreach (self::HISTORY_FILTERS as $name) {
            $value = $this->getFilter($name);
            if ($value !== '') {
                $query[$name] = $value;
            }
        }
        return $this->getUrl('customerpricing/pricelist/index', ['_query' => $query]);
    }

    public function getStatusOptions(): array
    {
        $options = [];
        foreach (self::STATUSES as $status) {
            $options[$status] = $this->getStatus($status);
        }
        return $options;
    }

    public function getStatus(string $status): Phrase
    {
        return match ($status) {
            'pending' => __('Pending review'),
            'active' => __('Active'),
            'rejected' => __('Rejected'),
            'superseded' => __('Superseded'),
            'retired' => __('Retired'),
            default => __('Unknown')
        };
    }

    public function getChangeLabel(string $kind): Phrase
    {
        return match ($kind) {
            'added' => __('Added'),
            'removed' => __('Removed'),
            'changed' => __('Changed'),
            default => __('Unknown')
        };
    }

    public function getPrice(array $row, string $currency): Phrase
    {
        return $row['price_type'] === 'percent'
            ? __('%1% off', $row['price_value'])
            : __('%1 %2', $currency, $row['price_value']);
    }

    private function parseId(mixed $value): ?int
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 4294967295]
        ]);
        return $id === false ? null : $id;
    }
}
