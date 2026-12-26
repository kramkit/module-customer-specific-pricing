<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Pricing;

/** Merge display-currency matrix amounts into a non-increasing whole-quantity schedule. */
class BreakSchedule
{
    public function merge(array $variant, array $offers): array
    {
        if (!isset($variant['price']) || !$offers) {
            return $variant;
        }
        $amounts = [1 => (float)$variant['price']];
        foreach (array_merge($variant['tiers'], $offers) as $step) {
            $qty = max(1, (int)ceil((float)$step['qty']));
            $price = (float)$step['price'];
            $amounts[$qty] = min($price, $amounts[$qty] ?? INF);
        }
        ksort($amounts, SORT_NUMERIC);
        $variant['price'] = $previous = $amounts[1];
        $variant['tiers'] = [];
        foreach ($amounts as $qty => $price) {
            if ($price < $previous) {
                $variant['tiers'][] = ['qty' => $qty, 'price' => $price];
                $previous = $price;
            }
        }
        return $variant;
    }
}
