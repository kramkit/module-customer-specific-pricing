<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Block\Adminhtml;

use KramKit\CustomerSpecificPricing\Model\Import\AdminBatchWorkflow;
use KramKit\CustomerSpecificPricing\Model\Import\BatchHistory;
use KramKit\CustomerSpecificPricing\Model\Import\CsvReader;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use Psr\Log\LoggerInterface;

class Batch extends Template
{
    private ?array $batches = null;
    private bool $hasNextPage = false;
    private ?string $historyError = null;

    public function __construct(
        Context $context,
        private readonly AdminBatchWorkflow $workflow,
        private readonly BatchHistory $history,
        private readonly LoggerInterface $logger,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function getImportReview(): ?array
    {
        return $this->workflow->getImportReview();
    }

    public function getUndoReview(): ?array
    {
        return $this->workflow->getUndoReview();
    }

    public function getWebsiteOptions(): array
    {
        $options = [];
        foreach ($this->_storeManager->getWebsites() as $website) {
            $options[$website->getId()] = $website->getName();
        }
        return $options;
    }

    public function getFilter(string $key): string
    {
        $value = $this->getRequest()->getParam($key, '');
        return is_string($value) ? $value : '';
    }

    public function getBatches(): array
    {
        if ($this->batches !== null) {
            return $this->batches;
        }
        $this->batches = [];
        try {
            $rows = $this->history->search(
                $this->getRequest()->getParam('website_id', ''),
                $this->getRequest()->getParam('batch_id', ''),
                $this->getPageNumber()
            );
            $this->hasNextPage = count($rows) > BatchHistory::PAGE_SIZE;
            $this->batches = array_slice($rows, 0, BatchHistory::PAGE_SIZE);
        } catch (LocalizedException $error) {
            $this->historyError = $error->getMessage();
        } catch (\Throwable $error) {
            $this->logger->critical($error);
            $this->historyError = (string) __('Batch history could not be loaded. Refresh the page to try again.');
        }
        return $this->batches;
    }

    public function getHistoryError(): ?string
    {
        $this->getBatches();
        return $this->historyError;
    }

    public function getPageNumber(): int
    {
        $page = $this->getRequest()->getParam('page', '1');
        if (!is_string($page) || !ctype_digit($page)) {
            return 1;
        }
        return max(1, min(intdiv(PHP_INT_MAX, BatchHistory::PAGE_SIZE), (int) $page));
    }

    public function hasNextPage(): bool
    {
        $this->getBatches();
        return $this->hasNextPage;
    }

    public function getPageUrl(int $page): string
    {
        return $this->getUrl('*/*/index', array_filter([
            'website_id' => $this->getFilter('website_id'),
            'batch_id' => $this->getFilter('batch_id'),
            'page' => $page
        ]));
    }

    public function isComplete(array $batch): bool
    {
        $count = (int) $batch['member_count'];
        return $count > 0 && $count <= CsvReader::MAX_ROWS
            && $count === (int) $batch['metadata_count']
            && $count === (int) $batch['min_batch_size'] && $count === (int) $batch['max_batch_size'];
    }

    public function getStatus(array $batch): Phrase
    {
        if (!$this->isComplete($batch)) {
            return __('Incomplete');
        }
        return match ((int) $batch['revoked_count']) {
            0 => __('Unchanged'),
            (int) $batch['member_count'] => __('All agreements revoked'),
            default => __('Some agreements revoked or replaced')
        };
    }
}
