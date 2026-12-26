<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Import;

use Magento\Backend\Model\Auth;
use Magento\Backend\Model\Session;
use Magento\Framework\Exception\LocalizedException;

class AdminBatchWorkflow
{
    private const IMPORT_REVIEW = 'kramkit_customer_pricing_import_review';
    private const UNDO_REVIEW = 'kramkit_customer_pricing_undo_review';
    public const REVIEW_MINUTES = 15;

    public function __construct(
        private readonly AdminUpload $upload,
        private readonly Importer $importer,
        private readonly BatchUndo $undo,
        private readonly Auth $auth,
        private readonly Session $session
    ) {
    }

    public function previewImport(mixed $file): void
    {
        $actorId = $this->requireActor();
        $this->session->unsetData(self::IMPORT_REVIEW);
        $path = $this->upload->getPath($file);
        $digest = @hash_file('sha256', $path);
        if ($digest === false) {
            throw new LocalizedException(__('The uploaded CSV file could not be read. Upload it again.'));
        }
        $preview = $this->importer->preview($path, $actorId, $digest);
        $this->storeReview(self::IMPORT_REVIEW, $actorId, $preview + ['digest' => $digest]);
    }

    /** @return array{batch_id: string, count: int} */
    public function applyImport(mixed $file, mixed $token, mixed $confirmation): array
    {
        $actorId = $this->requireActor();
        $this->requireConfirmation($confirmation);
        $review = $this->requireReview(self::IMPORT_REVIEW, $actorId, $token);
        $path = $this->upload->getPath($file);
        $this->session->unsetData(self::IMPORT_REVIEW);
        $count = $this->importer->import($path, true, $actorId, $review['digest']);
        return ['batch_id' => $this->importer->getBatchId(), 'count' => $count];
    }

    public function previewUndo(mixed $batchId): void
    {
        $actorId = $this->requireActor();
        $this->session->unsetData(self::UNDO_REVIEW);
        $id = is_string($batchId) ? $batchId : '';
        $count = $this->undo->undo($id);
        $this->storeReview(self::UNDO_REVIEW, $actorId, ['batch_id' => $id, 'count' => $count]);
    }

    /** @return array{batch_id: string, count: int} */
    public function applyUndo(mixed $token, mixed $confirmation): array
    {
        $actorId = $this->requireActor();
        $this->requireConfirmation($confirmation);
        $review = $this->requireReview(self::UNDO_REVIEW, $actorId, $token);
        $this->session->unsetData(self::UNDO_REVIEW);
        $count = $this->undo->undo($review['batch_id'], true, $actorId);
        return ['batch_id' => $review['batch_id'], 'count' => $count];
    }

    public function getImportReview(): ?array
    {
        return $this->getReview(self::IMPORT_REVIEW, $this->getActorId());
    }

    public function getUndoReview(): ?array
    {
        return $this->getReview(self::UNDO_REVIEW, $this->getActorId());
    }

    private function getActorId(): int
    {
        return (int) ($this->auth->getUser()?->getId() ?? 0);
    }

    private function requireActor(): int
    {
        $actorId = $this->getActorId();
        if ($actorId <= 0) {
            throw new LocalizedException(__('Sign in to the Admin again before using price imports.'));
        }
        return $actorId;
    }

    private function requireConfirmation(mixed $confirmation): void
    {
        if ($confirmation !== '1') {
            throw new LocalizedException(__('Confirm that you reviewed the operation before applying it.'));
        }
    }

    private function requireReview(string $key, int $actorId, mixed $token): array
    {
        $review = $this->getReview($key, $actorId);
        if ($review === null || !is_string($token) || !hash_equals($review['token'], $token)) {
            throw new LocalizedException(__('The review expired or changed. Run the preview again before applying it.'));
        }
        return $review;
    }

    private function getReview(string $key, int $actorId): ?array
    {
        $review = $this->session->getData($key);
        if (!is_array($review)) {
            return null;
        }
        if ($review['actor_id'] !== $actorId || $review['expires_at'] <= time()) {
            $this->session->unsetData($key);
            return null;
        }
        return $review;
    }

    private function storeReview(string $key, int $actorId, array $details): void
    {
        $this->session->setData($key, $details + [
            'actor_id' => $actorId,
            'token' => bin2hex(random_bytes(16)),
            'expires_at' => time() + self::REVIEW_MINUTES * 60
        ]);
    }
}
