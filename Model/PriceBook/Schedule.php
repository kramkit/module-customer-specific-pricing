<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\PriceBook;

use KramKit\CustomerSpecificPricing\Model\Pricing\Calculator;
use Magento\Catalog\Model\Product;

/** A buyer sees only winning prices, never the terms of a losing agreement. */
class Schedule
{
    public function __construct(private readonly Calculator $calculator)
    {
    }

    public function item(Product $product, string $quantity, array $rows, float $rate): ?array
    {
        $regular = (float)$product->getPrice();
        $qty = (float)$quantity;
        $decision = $this->calculator->winner($regular, $this->native($product, $qty), $qty, $rows, $rate);
        $higher = [];
        $end = null;
        foreach ($rows as $row) {
            if ((int)$row['agreement_id'] === $decision->agreementId) {
                $end = $row['ends_at'] ?? null;
            }
            if ((float)$row['min_qty'] > $qty) {
                $higher[(string)$row['min_qty']][] = $row;
            }
        }

        // Only a newly eligible term can improve on the preceding best price.
        // Recheck native tiers at the same quantity and evaluate each new contract once.
        ksort($higher, SORT_NUMERIC);
        $ceiling = $decision->price;
        $breaks = [];
        foreach ($higher as $threshold => $terms) {
            $amount = (float)$threshold;
            $next = $this->calculator->winner(
                $regular, min($ceiling, $this->native($product, $amount)), $amount, $terms, $rate
            );
            $ceiling = $next->price;
            if ($next->agreementId !== null) {
                $breaks[] = ['quantity' => self::quantity((string)$threshold), 'unit_price' => $next->price];
            }
        }
        if ($decision->agreementId === null && !$breaks) {
            return null;
        }
        return [
            'product' => $product, 'sku' => (string)$product->getSku(), 'name' => (string)$product->getName(),
            'quantity' => $quantity, 'unit_price' => $decision->agreementId === null ? null : $decision->price,
            'ends_at' => $end, 'breaks' => $breaks,
        ];
    }

    public static function quantity(string $value): string
    {
        return rtrim(rtrim(number_format((float)$value, 4, '.', ''), '0'), '.');
    }

    private function native(Product $product, float $qty): float
    {
        // The indexed final price is for one unit. Do not reuse it or mutate the displayed product.
        $copy = clone $product;
        $copy->setFinalPrice(null);
        return (float)$copy->getFinalPrice($qty);
    }
}
