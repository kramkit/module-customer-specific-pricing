<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Sync;

use KramKit\CustomerSpecificPricing\Api\ContractManagementInterface;
use KramKit\CustomerSpecificPricing\Api\Data\SyncResultInterface;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Exception\AuthorizationException;

class ContractManagement implements ContractManagementInterface
{
    public function __construct(
        private readonly ContractWriter $writer,
        private readonly UserContextInterface $actor
    ) {
    }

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
    ): SyncResultInterface {
        return $this->send($this->identity($websiteId, $source, $externalId) + [
            'operation' => 'upsert', 'revision' => $revision, 'customer_id' => $customerId, 'sku' => $sku,
            'currency_code' => $currencyCode, 'price_type' => $priceType, 'price_value' => $priceValue,
            'min_qty' => $minQty, 'starts_at' => $startsAt, 'ends_at' => $endsAt, 'reference' => $reference,
        ]);
    }

    public function revoke(string $websiteId, string $source, string $externalId, string $revision): SyncResultInterface
    {
        return $this->send($this->identity($websiteId, $source, $externalId) + [
            'operation' => 'revoke', 'revision' => $revision,
        ]);
    }

    public function status(string $websiteId, string $source, string $externalId): SyncResultInterface
    {
        return $this->writer->status(
            $this->identity($websiteId, $source, $externalId),
            (int)$this->actor->getUserType(),
            (int)$this->actor->getUserId()
        );
    }

    private function identity(string $websiteId, string $source, string $externalId): array
    {
        if (!in_array((int)$this->actor->getUserType(), [
            UserContextInterface::USER_TYPE_INTEGRATION, UserContextInterface::USER_TYPE_ADMIN,
        ], true) || (int)$this->actor->getUserId() < 1) {
            throw new AuthorizationException(__('A pricing integration or Admin identity is required.'));
        }
        return ['website_id' => $websiteId, 'external_source' => $source, 'external_id' => $externalId];
    }

    private function send(array $event): SyncResultInterface
    {
        return $this->writer->deliver([$event], true, (int)$this->actor->getUserType(), (int)$this->actor->getUserId())[0];
    }
}
