<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Api\Data;

/** Delivery receipt for a single website, source and external key. */
interface SyncResultInterface
{
    /** @return int */
    public function getRevision(): int;

    /** @return string */
    public function getOperation(): string;

    /** @return int|null */
    public function getAgreementId(): ?int;

    /** @return string */
    public function getResult(): string;

    /** @return string */
    public function getUpdatedAt(): string;
}
