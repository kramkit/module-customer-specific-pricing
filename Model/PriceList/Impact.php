<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\PriceList;

use KramKit\CustomerSpecificPricing\Model\Agreement\InputValidator;
use KramKit\CustomerSpecificPricing\Model\Pricing\AgreementLookup;
use KramKit\CustomerSpecificPricing\Model\Pricing\Calculator;
use KramKit\CustomerSpecificPricing\Model\Pricing\Simulator;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

/** Compare existing pricing with the outcome if the reviewed revision were published now. */
class Impact
{
    public function __construct(
        private readonly Manager $manager,
        private readonly StoreManagerInterface $stores,
        private readonly InputValidator $validator,
        private readonly Simulator $simulator,
        private readonly AgreementLookup $lookup,
        private readonly Calculator $calculator
    ) {
    }

    public function run(int $listId, string $snapshot, int $storeId, int $customerId, string $sku, string $qty): array
    {
        $context = $this->prepare($listId, $snapshot, $storeId);
        $result = $this->evaluate($context, $customerId, $sku, $qty);
        $this->assertCurrent($context);
        return $result;
    }

    /** The same pair of revisions and agreement timestamp apply to the entire demand sample. */
    public function prepare(int $listId, string $snapshot, int $storeId): array
    {
        $this->validator->validateId($storeId, 'store_id');
        [$draft, $previous] = $this->review($listId, $snapshot);
        $store = $this->stores->getStore($storeId);
        if ((int) $store->getWebsiteId() !== (int) $draft['website_id']
            || $store->getBaseCurrencyCode() !== $draft['currency_code']
        ) {
            throw new LocalizedException(__('Choose a store view on this price list’s website with the same base currency.'));
        }

        return [
            'store_id' => $storeId, 'store' => $store, 'draft' => $draft,
            'previous' => $previous, 'at' => time(),
            'before_rows' => $this->bySku($previous['rows'] ?? []),
            'after_rows' => $this->bySku($draft['rows']),
        ];
    }

    /** Load only the requested buyer/product pairs. This context belongs to one forecast. */
    public function prepareDemand(array $context, array $rows): array
    {
        $members = array_fill_keys(array_merge(
            $context['previous']['customer_ids'] ?? [],
            $context['draft']['customer_ids']
        ), true);
        $eligible = array_filter($rows, static fn (array $row): bool => isset($members[$row['customer_id']])
            && (isset($context['before_rows'][$row['sku']]) || isset($context['after_rows'][$row['sku']])));
        $context['catalog'] = $this->simulator->catalogBatch($context['store_id'], $eligible);
        $context['active'] = [];
        foreach ($context['catalog'] as $buyer => $products) {
            $ids = [];
            foreach ($products as $quantities) {
                foreach ($quantities as $catalog) {
                    $ids[$catalog['product_id']] = true;
                }
            }
            $context['active'][$buyer] = $this->lookup->active(
                $context['store'], $buyer, array_keys($ids), $context['at']
            );
        }
        return $context;
    }

    public function evaluate(array $context, int $customerId, string $sku, string $qty): array
    {
        $this->validator->validateId($customerId, 'customer_id');
        $this->validator->validateSku($sku);
        $draft = $context['draft'];
        $previous = $context['previous'];
        $listId = (int)$draft['list_id'];
        $wasMember = in_array($customerId, $previous['customer_ids'] ?? [], true);
        $willBeMember = in_array($customerId, $draft['customer_ids'], true);
        if (!$wasMember && !$willBeMember) {
            throw new LocalizedException(__('Enter a customer ID assigned to the current or pending revision.'));
        }
        $beforeRows = $context['before_rows'][$sku] ?? [];
        $afterRows = $context['after_rows'][$sku] ?? [];
        if (!$beforeRows && !$afterRows) {
            throw new LocalizedException(__('Enter an exact SKU from the current or pending revision.'));
        }

        if (isset($context['catalog'])) {
            $catalog = $context['catalog'][$customerId][$sku][$qty] ?? null;
            if ($catalog === null) {
                throw new LocalizedException(__('Check the buyer, product and quantity on this demand row.'));
            }
        } else {
            $catalog = $this->simulator->catalog($context['store_id'], $customerId, $sku, $qty);
        }
        $productId = $catalog['product_id'];
        if (!in_array($productId, array_map('intval', array_column(array_merge($beforeRows, $afterRows), 'product_id')), true)) {
            throw new LocalizedException(__('The exact SKU no longer matches a product on either revision.'));
        }
        $previousId = (int) $draft['previous_id'];
        $now = gmdate('Y-m-d H:i:s', $context['at']);
        $active = isset($context['active'])
            ? ($context['active'][$customerId][$productId] ?? [])
            : ($this->lookup->active($context['store'], $customerId, [$productId], $context['at'])[$productId] ?? []);
        $replacement = [];
        foreach ($active as $row) {
            if ($previousId === 0 || (int) ($row['price_list_id'] ?? 0) !== $previousId) {
                $replacement[] = $row;
            }
        }
        if ($willBeMember) {
            foreach ($afterRows as $row) {
                if ((int) $row['product_id'] === $productId
                    && ($row['starts_at'] === null || $row['starts_at'] <= $now)
                    && ($row['ends_at'] === null || $row['ends_at'] > $now)
                ) {
                    $replacement[] = $row + ['price_list_id' => $listId];
                }
            }
        }
        // Match AgreementLookup tie order after adding the proposed breaks.
        usort($replacement, static function (array $a, array $b): int {
            return bccomp((string) $b['min_qty'], (string) $a['min_qty'], 4)
                ?: (isset($a['price_list_id']) <=> isset($b['price_list_id']))
                ?: ((int) $a['agreement_id'] <=> (int) $b['agreement_id']);
        });
        $before = $this->price($catalog, $qty, $active, $previousId);
        $after = $this->price($catalog, $qty, $replacement, $listId);

        return [
            'currency' => $catalog['currency'],
            'enabled' => $catalog['enabled'],
            'before' => $before,
            'after' => $after,
            'difference' => round($after['price'] - $before['price'], 4),
            'evaluated_at' => $now,
        ];
    }

    public function assertCurrent(array $context): void
    {
        $draft = $context['draft'];
        [, $current] = $this->review((int)$draft['list_id'], $draft['snapshot']);
        if (($current['snapshot'] ?? null) !== ($context['previous']['snapshot'] ?? null)) {
            throw new LocalizedException(__('The active price list changed. Refresh the review before simulating again.'));
        }
    }

    private function review(int $listId, string $snapshot): array
    {
        $draft = $this->manager->detail($listId);
        if (!hash_equals($draft['snapshot'], $snapshot) || $draft['status'] !== 'pending' || !$draft['can_publish']) {
            throw new LocalizedException(__('Open a current pending revision with valid customers, products and currency.'));
        }

        $websiteId = (int) $draft['website_id'];
        $pending = $this->manager->search(1, $websiteId, $draft['code'], null, null, 'pending');
        $active = $this->manager->search(1, $websiteId, $draft['code'], null, null, 'active');
        $previousId = (int) $draft['previous_id'];
        if (array_map('intval', array_column($pending, 'list_id')) !== [$listId]
            || array_map('intval', array_column($active, 'list_id')) !== ($previousId ? [$previousId] : [])
        ) {
            throw new LocalizedException(__('The current or pending price list changed. Refresh the review before simulating again.'));
        }
        $previous = $previousId ? $this->manager->detail($previousId) : [];
        if ($previous && ($previous['status'] !== 'active' || (int) $previous['website_id'] !== $websiteId
            || $previous['code'] !== $draft['code'] || $previous['currency_code'] !== $draft['currency_code'])
        ) {
            throw new LocalizedException(__('The active price list changed. Refresh the review before simulating again.'));
        }
        return [$draft, $previous];
    }

    private function bySku(array $rows): array
    {
        $index = [];
        foreach ($rows as $row) {
            $index[$row['sku']][] = $row;
        }
        return $index;
    }

    private function price(array $catalog, string $qty, array $rows, int $listId): array
    {
        $decision = $this->calculator->winner(
            $catalog['regular'],
            $catalog['native'],
            (float) $qty,
            $rows,
            $catalog['currency_rate']
        );
        $sources = array_column($rows, 'price_list_id', 'agreement_id');
        $source = 'native';
        if ($decision->agreementId !== null) {
            $source = $listId > 0 && (int) ($sources[$decision->agreementId] ?? 0) === $listId ? 'this_list' : 'other';
        }
        return ['price' => $decision->price, 'source' => $source];
    }
}
