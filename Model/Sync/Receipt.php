<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Sync;

use KramKit\CustomerSpecificPricing\Api\Data\SyncResultInterface;

final class Receipt implements SyncResultInterface
{
    public function __construct(private readonly array $state, private readonly string $result)
    {
    }

    public function getRevision(): int
    {
        return (int)$this->state['revision'];
    }

    public function getOperation(): string
    {
        return $this->state['operation'];
    }

    public function getAgreementId(): ?int
    {
        return isset($this->state['agreement_id']) ? (int)$this->state['agreement_id'] : null;
    }

    public function getResult(): string
    {
        return $this->result;
    }

    public function getUpdatedAt(): string
    {
        return $this->state['updated_at'];
    }
}
