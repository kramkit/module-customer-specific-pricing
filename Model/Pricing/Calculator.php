<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Pricing;

/** Compare base catalog amounts before tax conversion, cart rules and display rounding. */
class Calculator
{
    public function decide(
        float $regular,
        float $native,
        float $quantity,
        array $breaks,
        float $currencyRate = 1.0
    ): Decision {
        return $this->calculate($regular, $native, $quantity, $breaks, $currencyRate, true);
    }

    public function winner(
        float $regular,
        float $native,
        float $quantity,
        array $breaks,
        float $currencyRate = 1.0
    ): Decision {
        return $this->calculate($regular, $native, $quantity, $breaks, $currencyRate, false);
    }

    private function calculate(
        float $regular,
        float $native,
        float $quantity,
        array $breaks,
        float $currencyRate,
        bool $includeCandidates
    ): Decision {
        $price = $native;
        $winner = null;
        $candidates = [];
        $regularAmount = null;
        $qty = number_format($quantity, 4, '.', '');

        foreach ($breaks as $row) {
            $id = (int)$row['agreement_id'];
            if (bccomp($qty, (string)$row['min_qty'], 4) < 0) {
                if ($includeCandidates) {
                    $candidates[$id] = ['status' => 'below_minimum', 'min_qty' => $row['min_qty']];
                }
                continue;
            }
            $value = (string)$row['price_value'];
            $amount = match ($row['price_type']) {
                'fixed' => $value,
                'percent' => bcadd(
                    bcdiv(
                        bcmul(
                            $regularAmount ??= number_format($regular, 4, '.', ''),
                            bcsub('100', $value, 4),
                            8
                        ),
                        '100',
                        8
                    ),
                    '0.00005',
                    4
                ),
                default => '0',
            };
            $candidate = (float)$amount;
            // Quote items round the unit amount before multiplication. Never turn a discount into a free line.
            $valid = round($candidate, 2) > 0 && round($candidate * $currencyRate, 2) > 0;
            if ($includeCandidates) {
                $candidates[$id] = ['status' => $valid ? 'eligible' : 'invalid', 'amount' => $amount];
            }
            // Lookup returns higher thresholds first. Native wins ties, then the highest threshold.
            if ($valid && $candidate < $price) {
                $price = $candidate;
                $winner = $id;
            }
        }
        if ($includeCandidates && $winner !== null) {
            $candidates[$winner]['status'] = 'selected';
        }
        return new Decision($price, $winner, $candidates);
    }
}
