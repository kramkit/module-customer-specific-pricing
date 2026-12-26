<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Reminder\Config;

use Magento\Framework\Data\OptionSourceInterface;

final class Hour implements OptionSourceInterface
{
    public const LAST = 23;

    public function toOptionArray(): array
    {
        return array_map(
            static fn (int $hour): array => ['value' => $hour, 'label' => sprintf('%02d:00', $hour)],
            range(0, self::LAST)
        );
    }
}
