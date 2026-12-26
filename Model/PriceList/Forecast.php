<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\PriceList;

use KramKit\CustomerSpecificPricing\Model\Config;
use Magento\Framework\Exception\LocalizedException;

/** Apply both revisions to the same units of demand, before tax, cart rules and checkout rounding. */
class Forecast
{
    public function __construct(
        private readonly Impact $impact,
        private readonly Demand $demand,
        private readonly Config $config
    ) {
    }

    public function run(int $listId, string $snapshot, int $storeId, string $mode, int $days, string $csv): array
    {
        if (!in_array($days, [7, 30, 90], true) || !in_array($mode, ['sample', 'history'], true)
            || ($mode === 'history' && $csv !== '')
        ) {
            throw new LocalizedException(__('Choose sample demand or a supported order history window.'));
        }
        $context = $this->impact->prepare($listId, $snapshot, $storeId);
        $data = $mode === 'sample' ? $this->demand->sample($csv) : $this->demand->history($context, $days);
        $context = $this->impact->prepareDemand($context, $data['rows']);
        $summary = [
            'before' => '0.0000', 'after' => '0.0000', 'difference' => '0.0000',
            'increases' => 0, 'decreases' => 0, 'unchanged' => 0, 'customers' => 0,
            'units' => '0.0000', 'occurrences' => 0,
            'increase_amount' => '0.0000', 'decrease_amount' => '0.0000',
            'customers_higher' => 0, 'customers_lower' => 0, 'customers_unchanged' => 0,
        ];
        $buyers = [];
        $rows = [];
        foreach ($data['rows'] as $index => $input) {
            try {
                $prices = $this->impact->evaluate($context, $input['customer_id'], $input['sku'], $input['qty']);
            } catch (LocalizedException) {
                throw new LocalizedException($mode === 'sample'
                    ? __('Check the buyer, product and quantity on demand row %1 against both revisions.', $index + 2)
                    : __('An order line could not be repriced. Check the current customers, SKUs and website assignments.'));
            }
            $units = bcmul($input['qty'], (string)$input['occurrences'], 4);
            $summary['occurrences'] += $input['occurrences'];
            $summary['units'] = bcadd($summary['units'], $units, 4);
            $row = $input;
            $amounts = [];
            foreach (['before', 'after'] as $side) {
                $row[$side] = number_format($prices[$side]['price'], 4, '.', '');
                $row[$side . '_source'] = $prices[$side]['source'];
                $amounts[$side] = bcadd(bcmul($row[$side], $units, 8), '0.00005', 4);
                $summary[$side] = bcadd($summary[$side], $amounts[$side], 4);
            }
            $row['difference'] = bcsub($amounts['after'], $amounts['before'], 4);
            $buyer = $input['customer_id'];
            $buyers[$buyer] = bcadd($buyers[$buyer] ?? '0', $row['difference'], 4);
            // Opposing changes on separate lines can cancel out for a buyer or for the whole list.
            $amount = bccomp($row['difference'], '0', 4) > 0 ? 'increase_amount' : 'decrease_amount';
            $summary[$amount] = bcadd($summary[$amount], $row['difference'], 4);
            $key = match (bccomp($row['after'], $row['before'], 4)) {
                1 => 'increases', -1 => 'decreases', default => 'unchanged',
            };
            ++$summary[$key];
            $rows[] = $row;
        }
        $summary['difference'] = bcsub($summary['after'], $summary['before'], 4);
        $summary['customers'] = count($buyers);
        foreach ($buyers as $change) {
            $key = match (bccomp($change, '0', 4)) {
                1 => 'customers_higher', -1 => 'customers_lower', default => 'customers_unchanged',
            };
            ++$summary[$key];
        }
        $this->impact->assertCurrent($context);
        return [
            'currency' => $context['draft']['currency_code'], 'enabled' => $this->config->isEnabled($storeId),
            'evaluated_at' => gmdate('Y-m-d H:i:s', $context['at']), 'truncated' => $data['truncated'],
            'mode' => $mode, 'days' => $days, 'summary' => $summary, 'rows' => $rows,
        ];
    }
}
