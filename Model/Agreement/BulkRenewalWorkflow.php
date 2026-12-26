<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Agreement;

use Magento\Backend\Model\Auth;
use Magento\Backend\Model\Session;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;

class BulkRenewalWorkflow
{
    public const MANAGE_RESOURCE = 'KramKit_CustomerSpecificPricing::manage';
    public const BULK_RESOURCE = 'KramKit_CustomerSpecificPricing::bulk';
    public const APPROVE_INCREASE_RESOURCE = 'KramKit_CustomerSpecificPricing::approve_increase';
    public const REVIEW_MINUTES = 15;
    private const SESSION_KEY = 'kramkit_customer_pricing_bulk_renewal_review';
    private const DRAFT_KEY = 'kramkit_customer_pricing_bulk_renewal_draft';

    public function __construct(
        private readonly BulkRenewal $bulkRenewal,
        private readonly Renewal $renewal,
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly AuthorizationInterface $authorization
    ) {
    }

    public function isAllowed(): bool
    {
        return $this->authorization->isAllowed(self::MANAGE_RESOURCE)
            && $this->authorization->isAllowed(self::BULK_RESOURCE);
    }

    public function canApproveIncrease(): bool
    {
        return $this->authorization->isAllowed(self::APPROVE_INCREASE_RESOURCE);
    }

    public function startDraft(mixed $ids): void
    {
        $actorId = $this->requireActor();
        $this->session->unsetData(self::SESSION_KEY);
        $this->session->unsetData(self::DRAFT_KEY);
        $agreementIds = $this->bulkRenewal->validateAgreementIds($ids);
        $this->storeDraft($actorId, implode(', ', $agreementIds), '', '');
    }

    public function preview(mixed $ids, mixed $endsAt, mixed $adjustment): void
    {
        $actorId = $this->requireActor();
        $this->session->unsetData(self::SESSION_KEY);
        $this->storeDraft($actorId, $ids, $endsAt, $adjustment);
        $preview = $this->bulkRenewal->preview($ids, $endsAt, $adjustment);
        $this->session->setData(self::SESSION_KEY, $preview + [
            'actor_id' => $actorId,
            'token' => bin2hex(random_bytes(16)),
            'expires_at' => time() + self::REVIEW_MINUTES * 60
        ]);
    }

    private function storeDraft(int $actorId, mixed $ids, mixed $endsAt, mixed $adjustment): void
    {
        $this->session->setData(self::DRAFT_KEY, [
            'actor_id' => $actorId,
            'values' => [
                'agreement_ids' => is_string($ids) ? substr($ids, 0, 4096) : '',
                'ends_at' => is_string($endsAt) ? substr($endsAt, 0, 25) : '',
                'adjustment' => is_string($adjustment) ? substr($adjustment, 0, 15) : ''
            ]
        ]);
    }

    /** @return array<int, int> Predecessor IDs mapped to successor IDs */
    public function apply(mixed $token, mixed $confirmation, mixed $increaseAcknowledgement): array
    {
        $actorId = $this->requireActor();
        $review = $this->readReview($actorId);
        if ($review === null || !is_string($token) || !hash_equals($review['token'], $token)) {
            throw new LocalizedException(__('Review the current renewal terms before scheduling.'));
        }
        if ($confirmation !== '1') {
            throw new LocalizedException(__('Confirm that you reviewed all proposed renewals.'));
        }
        if ($review['increases'] > 0) {
            if (!$this->canApproveIncrease()) {
                throw new LocalizedException(__('Your Admin role cannot approve price increases.'));
            }
            if ($increaseAcknowledgement !== '1') {
                throw new LocalizedException(__('Acknowledge the marked potential price increases before scheduling.'));
            }
        }

        $this->session->unsetData(self::SESSION_KEY);
        $successors = $this->renewal->scheduleMany($review['reviews'], $actorId);
        $this->session->unsetData(self::DRAFT_KEY);
        return $successors;
    }

    public function getDraft(): array
    {
        $actorId = $this->actorId();
        if (!$this->isAllowed() || $actorId <= 0) {
            return [];
        }
        $draft = $this->session->getData(self::DRAFT_KEY);
        return ($draft['actor_id'] ?? null) === $actorId ? $draft['values'] : [];
    }

    public function getReview(): ?array
    {
        $actorId = $this->actorId();
        return $this->isAllowed() && $actorId > 0 ? $this->readReview($actorId) : null;
    }

    private function readReview(int $actorId): ?array
    {
        $review = $this->session->getData(self::SESSION_KEY);
        if (!is_array($review)) {
            return null;
        }
        if ($review['actor_id'] !== $actorId || $review['expires_at'] <= time()) {
            $this->session->unsetData(self::SESSION_KEY);
            return null;
        }
        return $review;
    }

    private function requireActor(): int
    {
        if (!$this->isAllowed()) {
            throw new LocalizedException(__('Your Admin role cannot use mass renewal.'));
        }
        $actorId = $this->actorId();
        if ($actorId <= 0) {
            throw new LocalizedException(__('Sign in to the Admin again before using mass renewal.'));
        }
        return $actorId;
    }

    private function actorId(): int
    {
        return (int) ($this->auth->getUser()?->getId() ?? 0);
    }
}
