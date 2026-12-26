<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Api;

/** Restricted, website-scoped integration operations for a single external contract key. */
interface ContractManagementInterface
{
    /**
     * Deliver the complete terms for one revision.
     *
     * @param string $websiteId
     * @param string $source
     * @param string $externalId
     * @param string $revision
     * @param string $customerId
     * @param string $sku
     * @param string $currencyCode
     * @param string $priceType
     * @param string $priceValue
     * @param string $minQty
     * @param string $startsAt
     * @param string $endsAt
     * @param string $reference
     * @return \KramKit\CustomerSpecificPricing\Api\Data\SyncResultInterface
     */
    public function upsert(
        string $websiteId,
        string $source,
        string $externalId,
        string $revision,
        string $customerId,
        string $sku,
        string $currencyCode,
        string $priceType,
        string $priceValue,
        string $minQty = '1',
        string $startsAt = '',
        string $endsAt = '',
        string $reference = ''
    ): Data\SyncResultInterface;

    /**
     * Revoke the linked agreement or reserve a cancellation revision before the first price arrives.
     *
     * @param string $websiteId
     * @param string $source
     * @param string $externalId
     * @param string $revision
     * @return \KramKit\CustomerSpecificPricing\Api\Data\SyncResultInterface
     */
    public function revoke(string $websiteId, string $source, string $externalId, string $revision): Data\SyncResultInterface;

    /**
     * Read the latest accepted delivery receipt.
     *
     * @param string $websiteId
     * @param string $source
     * @param string $externalId
     * @return \KramKit\CustomerSpecificPricing\Api\Data\SyncResultInterface
     */
    public function status(string $websiteId, string $source, string $externalId): Data\SyncResultInterface;
}
