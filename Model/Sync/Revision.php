<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Sync;

use KramKit\CustomerSpecificPricing\Model\Agreement\InputValidator;
use Magento\Framework\Exception\LocalizedException;

/** Normalize before comparing deliveries so field order and decimal padding do not affect a retry. */
final class Revision
{
    private const KEY = ['website_id', 'external_source', 'external_id'];
    private const TERMS = [
        'customer_id', 'sku', 'currency_code', 'min_qty', 'price_type', 'price_value', 'starts_at', 'ends_at', 'reference'
    ];

    public function __construct(private readonly InputValidator $validator)
    {
    }

    public function key(array $input): array
    {
        $source = $input['external_source'] ?? null;
        $id = $input['external_id'] ?? null;
        if (!is_string($source) || !preg_match('/\A[a-z0-9][a-z0-9_-]{0,31}\z/', $source)
            || !is_string($id) || !preg_match('/\A[a-z0-9][a-z0-9_-]{0,63}\z/', $id)
        ) {
            throw new LocalizedException(__('Enter a lowercase source and contract key using letters, digits, underscores or hyphens.'));
        }
        return [
            'website_id' => $this->validator->validateId($input['website_id'] ?? null, 'website_id'),
            'external_source' => $source,
            'external_id' => $id,
        ];
    }

    public function parse(array $input): array
    {
        $key = $this->key($input);
        $revision = $this->validator->validateId($input['revision'] ?? null, 'revision');
        $action = $input['operation'] ?? null;
        if (!in_array($action, ['upsert', 'revoke'], true)) {
            throw new LocalizedException(__('Choose upsert or revoke.'));
        }
        $fields = array_merge(self::KEY, ['revision', 'operation'], $action === 'upsert' ? self::TERMS : []);
        if (array_diff(array_keys($input), $fields)) {
            throw new LocalizedException(__('The delivery contains fields that are not valid for this operation.'));
        }
        $terms = $action === 'upsert' ? $this->validator->validate($input) : null;
        return [
            'key' => $key,
            'revision' => $revision,
            'operation' => $action,
            'terms' => $terms,
            'fingerprint' => hash('sha256', json_encode([$action, $terms], JSON_THROW_ON_ERROR)),
        ];
    }

    public function isReplay(array $incoming, array $current): bool
    {
        $previous = (int)$current['revision'];
        if ($incoming['revision'] < $previous) {
            throw new LocalizedException(__('A newer revision was already accepted.'));
        }
        if ($incoming['revision'] > $previous) {
            return false;
        }
        if (!hash_equals((string)$current['fingerprint'], $incoming['fingerprint'])) {
            throw new LocalizedException(__('This revision already has different terms. Send a higher revision.'));
        }
        return true;
    }
}
