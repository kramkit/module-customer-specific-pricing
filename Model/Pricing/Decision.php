<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Pricing;

final readonly class Decision
{
    public function __construct(
        public float $price,
        public ?int $agreementId,
        public array $candidates
    ) {
    }
}
