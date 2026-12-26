<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Reminder\Config;

use Magento\Framework\Data\OptionSourceInterface;

final class Days implements OptionSourceInterface
{
    public const VALUES = [7, 30, 90];

    public function toOptionArray(): array
    {
        return array_map(
            static fn (int $days): array => ['value' => $days, 'label' => __('%1 days', $days)],
            self::VALUES
        );
    }
}
