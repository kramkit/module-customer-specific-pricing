<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Block\Adminhtml;

use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Agreement\Create;
use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Agreement\Explain;
use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Agreement\Renew;
use KramKit\CustomerSpecificPricing\Model\Agreement\InputValidator;
use KramKit\CustomerSpecificPricing\Model\Agreement\Renewal;
use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use KramKit\CustomerSpecificPricing\Model\Agreement\Replacement;
use KramKit\CustomerSpecificPricing\Model\Pricing\Calculator;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use Psr\Log\LoggerInterface;

class Workbench extends Template
{
    private const FILTERS = [
        'agreement_id', 'website_id', 'customer_id', 'sku', 'expires_within', 'agreement_status', 'agreement_ownership'
    ];
    private const EXPIRY_WINDOWS = ['7', '30', '90'];
    private const STATUSES = ['current', 'scheduled', 'expired', 'revoked'];

    private ?array $rows = null;
    private ?array $formData = null;
    private ?array $websites = null;
    private bool $hasNextPage = false;
    private bool $loadFailed = false;
    private bool $simulationLoaded = false;
    private ?array $simulation = null;
    private bool $replacementLoaded = false;
    private ?array $replacementAgreement = null;
    private bool $renewalLoaded = false;
    private ?array $renewalAgreement = null;
    private ?int $currentTimestamp = null;

    public function __construct(
        Context $context,
        private readonly AgreementManager $agreementManager,
        private readonly LoggerInterface $logger,
        private readonly Replacement $replacement,
        private readonly Renewal $renewal,
        private readonly InputValidator $agreementValidator,
        private readonly ProductRepositoryInterface $products,
        private readonly Calculator $calculator,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function canViewLists(): bool
    {
        return $this->_authorization->isAllowed('KramKit_CustomerSpecificPricing::lists');
    }

    public function canManageBulk(): bool
    {
        return $this->canManage() && $this->_authorization->isAllowed('KramKit_CustomerSpecificPricing::bulk');
    }

    public function canManage(): bool
    {
        return $this->_authorization->isAllowed('KramKit_CustomerSpecificPricing::manage');
    }

    public function getFilters(): array
    {
        $filters = [];
        foreach (self::FILTERS as $key) {
            $value = $this->getRequest()->getParam($key, '');
            $raw = is_scalar($value) ? (string) $value : '';
            $filters[$key] = $key === 'sku' ? $raw : trim($raw);
        }
        return $filters;
    }

    public function hasInvalidFilters(): bool
    {
        foreach (self::FILTERS as $key) {
            if (!is_scalar($this->getRequest()->getParam($key, ''))) {
                return true;
            }
        }
        $filters = $this->getFilters();
        $days = $filters['expires_within'];
        $status = $filters['agreement_status'];
        if (!in_array($days, ['', ...self::EXPIRY_WINDOWS], true)
            || !in_array($filters['agreement_ownership'], ['', 'manual', 'external'], true)
        ) {
            return true;
        }
        $expiryStatuses = array_map(static fn (string $window): string => 'expires_' . $window, self::EXPIRY_WINDOWS);
        if (!in_array($status, ['', ...self::STATUSES, ...$expiryStatuses], true)
            || ($days !== '' && !in_array($status, ['', 'current', 'expires_' . $days], true))
        ) {
            return true;
        }
        foreach (['agreement_id', 'website_id', 'customer_id'] as $key) {
            $value = $filters[$key];
            if ($value !== '' && (!ctype_digit($value) || (int) $value <= 0)) {
                return true;
            }
        }
        return false;
    }

    public function getRows(): array
    {
        if ($this->rows !== null) {
            return $this->rows;
        }
        $this->rows = [];
        if ($this->hasInvalidFilters()) {
            return $this->rows;
        }
        try {
            $filters = array_filter($this->getFilters(), static fn (string $value): bool => $value !== '');
            $status = $filters['agreement_status'] ?? '';
            if (str_starts_with($status, 'expires_')) {
                $filters['expires_within'] = substr($status, strlen('expires_'));
                unset($filters['agreement_status']);
            }
            $rows = $this->agreementManager->search(
                $filters,
                $this->getPageSize() + 1,
                ($this->getPageNumber() - 1) * $this->getPageSize(),
                $this->currentTimestamp ??= time()
            );
            $this->hasNextPage = count($rows) > $this->getPageSize();
            $this->rows = array_slice($rows, 0, $this->getPageSize());
        } catch (\Throwable $exception) {
            $this->loadFailed = true;
            $this->logger->critical($exception);
        }
        return $this->rows;
    }

    public function hasNextPage(): bool
    {
        $this->getRows();
        return $this->hasNextPage;
    }

    public function hasLoadFailed(): bool
    {
        $this->getRows();
        return $this->loadFailed;
    }

    public function getPageSize(): int
    {
        $value = $this->getRequest()->getParam('limit', 25);
        return is_scalar($value) && (int) $value === 50 ? 50 : 25;
    }

    public function getPageNumber(): int
    {
        $value = $this->getRequest()->getParam('page', 1);
        return is_scalar($value) ? max(1, min(10000, (int) $value)) : 1;
    }

    public function getPageUrl(?int $page = null, array $actionParams = []): string
    {
        return $this->getUrl('*/*/index', $actionParams + ['_query' => array_merge(
            array_filter($this->getFilters(), static fn (string $value): bool => $value !== ''),
            ['page' => $page ?? $this->getPageNumber(), 'limit' => $this->getPageSize()]
        )]);
    }

    public function getWebsites(): array
    {
        if ($this->websites !== null) {
            return $this->websites;
        }
        $this->websites = [];
        foreach ($this->_storeManager->getWebsites() as $website) {
            $id = (int) $website->getId();
            $this->websites[$id] = [
                'id' => $id,
                'name' => (string) $website->getName(),
                'currency' => (string) $website->getBaseCurrencyCode()
            ];
        }
        return $this->websites;
    }

    public function getWebsiteLabel(int $websiteId): string
    {
        $website = $this->getWebsites()[$websiteId] ?? null;
        return $website ? $website['name'] . ' (' . $website['currency'] . ')' : (string) __('Website #%1', $websiteId);
    }

    public function getFormValue(string $key, string $default = ''): string
    {
        if ($this->formData === null) {
            $data = $this->_backendSession->getData(Create::FORM_DATA_KEY);
            $this->formData = is_array($data) ? $data : $this->getCreatePrefill();
            $this->_backendSession->unsetData(Create::FORM_DATA_KEY);
        }
        $value = $this->formData[$key] ?? $default;
        return is_scalar($value) ? (string) $value : $default;
    }

    private function getCreatePrefill(): array
    {
        $filters = $this->getFilters();
        $prefill = [];
        try {
            $prefill['customer_id'] = $this->agreementValidator->validateId($filters['customer_id'], 'customer_id');
        } catch (LocalizedException) {
            // The create form can still be used without a customer filter.
        }
        try {
            $prefill['sku'] = $this->agreementValidator->validateSku($filters['sku']);
        } catch (LocalizedException) {
            // The create form can still be used without a SKU filter.
        }
        return $prefill;
    }

    public function getStatus(array $row): string
    {
        if (!empty($row['revoked_at'])) {
            return 'revoked';
        }
        $now = gmdate('Y-m-d H:i:s', $this->currentTimestamp ??= time());
        if (!empty($row['ends_at']) && $row['ends_at'] <= $now) {
            return 'expired';
        }
        if (!empty($row['starts_at']) && $row['starts_at'] > $now) {
            return 'scheduled';
        }
        return 'active';
    }

    public function getStatusLabel(array $row): Phrase
    {
        return match ($this->getStatus($row)) {
            'revoked' => __('Revoked'),
            'expired' => __('Expired'),
            'scheduled' => __('Scheduled'),
            default => __('Active window')
        };
    }

    public function getPriceLabel(array $row): Phrase
    {
        return ($row['price_type'] ?? '') === 'percent'
            ? __('%1% off regular price', $this->formatDecimal((string) ($row['price_value'] ?? '')))
            : __('%1 %2 fixed', (string) ($row['currency_code'] ?? ''), $this->formatDecimal((string) ($row['price_value'] ?? '')));
    }

    public function formatDecimal(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }

    public function getStoreViews(): array
    {
        $stores = [];
        foreach ($this->_storeManager->getStores() as $store) {
            $stores[] = [
                'id' => (int) $store->getId(),
                'label' => $this->getWebsiteLabel((int) $store->getWebsiteId()) . ' / ' . $store->getName()
            ];
        }
        return $stores;
    }

    public function getSimulation(): ?array
    {
        if (!$this->simulationLoaded) {
            $data = $this->_backendSession->getData(Explain::RESULT_KEY);
            $this->simulation = is_array($data) ? $data : null;
            $this->_backendSession->unsetData(Explain::RESULT_KEY);
            $this->simulationLoaded = true;
        }
        return $this->simulation;
    }

    public function getCandidateStatusLabel(string $status): Phrase
    {
        return match ($status) {
            'below_minimum' => __('Below minimum quantity'),
            'eligible' => __('Eligible'),
            'selected' => __('Selected'),
            default => __('Invalid')
        };
    }

    public function getActorLabel(int $actorId): Phrase
    {
        return $actorId === 0 ? __('CLI') : __('Admin #%1', $actorId);
    }

    public function hasReplacementRequested(): bool
    {
        return $this->canManage() && $this->getRequest()->getParam('replace_id', '') !== '';
    }

    public function getReplacementAgreement(): ?array
    {
        if ($this->replacementLoaded) {
            return $this->replacementAgreement;
        }
        $this->replacementLoaded = true;
        if (!$this->hasReplacementRequested()) {
            return null;
        }
        $id = $this->getRequest()->getParam('replace_id');
        if (!is_scalar($id) || !ctype_digit((string) $id) || (int) $id <= 0) {
            return null;
        }
        try {
            $rows = $this->agreementManager->search(['agreement_id' => (int) $id], 1);
            $row = $rows[0] ?? null;
            if ($row && !$this->isExternallyManaged($row) && !in_array($this->getStatus($row), ['revoked', 'expired'], true)) {
                $this->replacementAgreement = $row;
            }
        } catch (\Throwable $exception) {
            $this->logger->critical($exception);
        }
        return $this->replacementAgreement;
    }

    public function getReplacementSnapshot(array $row): string
    {
        return $this->replacement->snapshot($row);
    }

    public function isExternallyManaged(array $row): bool
    {
        return isset($row['external_source']);
    }

    public function canRenew(array $row): bool
    {
        return $this->renewal->canSchedule($row, gmdate('Y-m-d H:i:s', $this->currentTimestamp ??= time()));
    }

    public function hasRenewalRequested(): bool
    {
        return $this->canManage() && $this->getRequest()->getParam('renew_id', '') !== '';
    }

    public function getRenewalAgreement(): ?array
    {
        if ($this->renewalLoaded) {
            return $this->renewalAgreement;
        }
        $this->renewalLoaded = true;
        if (!$this->hasRenewalRequested()) {
            return null;
        }
        try {
            $id = $this->agreementValidator->validateId($this->getRequest()->getParam('renew_id'), 'agreement_id');
            $row = $this->agreementManager->search(['agreement_id' => $id], 1)[0] ?? null;
            if ($row && $this->canRenew($row)) {
                $this->renewalAgreement = $row;
            }
        } catch (LocalizedException) {
            return null;
        } catch (\Throwable $exception) {
            $this->logger->critical($exception);
        }
        return $this->renewalAgreement;
    }

    public function getRenewalSnapshot(array $row): string
    {
        return $this->renewal->snapshot($row);
    }

    public function getRenewalReview(array $row): ?array
    {
        $review = $this->_backendSession->getData(Renew::REVIEW_KEY);
        if (!is_array($review) || ($review['expires_at'] ?? 0) <= time()
            || $review['agreement_id'] !== (int) $row['agreement_id']
            || !hash_equals($review['snapshot'], $this->getRenewalSnapshot($row))
        ) {
            return null;
        }
        return $review;
    }

    public function isRenewalReviewRequested(array $review): bool
    {
        $token = $this->getRequest()->getParam('renew_review');
        return is_string($token) && hash_equals($review['token'], $token);
    }

    public function getRenewalPriceEstimate(array $previous, array $successor): ?array
    {
        try {
            $website = $this->_storeManager->getWebsite((int) $previous['website_id']);
            $store = $website->getDefaultStore();
            if (!$store || $website->getBaseCurrencyCode() !== $previous['currency_code']) {
                return null;
            }
            $product = $this->products->getById((int) $previous['product_id'], false, (int) $store->getId());
            $regular = (float) $product->getPrice();
            if ($product->getSku() !== $previous['sku'] || !is_finite($regular) || $regular <= 0
                || !in_array((int) $previous['website_id'], array_map('intval', $product->getWebsiteIds()), true)
            ) {
                return null;
            }
            $decision = $this->calculator->decide($regular, $regular, (float) $previous['min_qty'], [
                $previous,
                $successor + ['agreement_id' => 0]
            ]);
            $before = $decision->candidates[(int) $previous['agreement_id']];
            $after = $decision->candidates[0];
            if ($before['status'] === 'invalid' || $after['status'] === 'invalid') {
                return null;
            }
            return [
                'regular' => $this->formatDecimal(number_format($regular, 4, '.', '')),
                'before' => $this->formatDecimal($before['amount']),
                'after' => $this->formatDecimal($after['amount']),
                'difference' => $this->formatDecimal(bcsub($after['amount'], $before['amount'], 4)),
                'store' => (string) $store->getName()
            ];
        } catch (LocalizedException) {
            return null;
        } catch (\Throwable $exception) {
            $this->logger->critical($exception);
            return null;
        }
    }
}
