<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Sync;

use KramKit\CustomerSpecificPricing\Model\Agreement\InputValidator;
use KramKit\CustomerSpecificPricing\Model\Sync\Revision;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RevisionTest extends TestCase
{
    private const EVENT = [
        'website_id' => '2',
        'external_source' => 'erp_1',
        'external_id' => 'contract-17',
        'revision' => '3',
        'operation' => 'upsert',
        'customer_id' => '17',
        'sku' => 'Bügel-東京',
        'currency_code' => 'EUR',
        'price_type' => 'fixed',
        'price_value' => '12.5',
    ];

    private function revisions(): Revision
    {
        return new Revision(new InputValidator());
    }

    public function testNormalizesEquivalentDeliveriesForReplay(): void
    {
        $revision = $this->revisions();
        $first = $revision->parse(self::EVENT);
        $retry = $revision->parse(array_reverse(array_replace(self::EVENT, [
            'website_id' => 2, 'customer_id' => 17, 'revision' => 3,
            'min_qty' => '1.0000', 'price_value' => '012.5000', 'starts_at' => '', 'reference' => '',
        ])));
        self::assertSame(['website_id' => 2, 'external_source' => 'erp_1', 'external_id' => 'contract-17'], $first['key']);
        self::assertSame('12.5000', $first['terms']['price_value']);
        self::assertSame($first['fingerprint'], $retry['fingerprint']);
        self::assertTrue($revision->isReplay($retry, $first));
    }

    public function testRejectsConflictingAndOutdatedRevisionsAndAcceptsNewer(): void
    {
        $revision = $this->revisions();
        $current = $revision->parse(self::EVENT);
        $conflict = $revision->parse(array_replace(self::EVENT, ['price_value' => '13']));
        $older = $revision->parse(array_replace(self::EVENT, ['revision' => '2']));
        $newer = $revision->parse(array_replace(self::EVENT, ['revision' => '4']));
        self::assertFalse($revision->isReplay($newer, $current));
        foreach ([$conflict, $older] as $event) {
            try {
                $revision->isReplay($event, $current);
                self::fail('Expected a rejected revision.');
            } catch (LocalizedException $error) {
                self::assertNotEmpty($error->getMessage());
            }
        }
    }

    public function testRevokeHasDistinctFingerprintAndNoTerms(): void
    {
        $revision = $this->revisions();
        $upsert = $revision->parse(self::EVENT);
        $revoke = $revision->parse(array_intersect_key(self::EVENT, array_flip([
            'website_id', 'external_source', 'external_id', 'revision',
        ])) + ['operation' => 'revoke']);
        self::assertNull($revoke['terms']);
        self::assertNotSame($upsert['fingerprint'], $revoke['fingerprint']);
        self::assertTrue($revision->isReplay($revoke, $revoke));
        $this->expectException(LocalizedException::class);
        $revision->isReplay($revoke, $upsert);
    }

    #[DataProvider('invalidFields')]
    public function testRejectsInvalidKeysAndEvents(array $changes): void
    {
        $this->expectException(LocalizedException::class);
        $this->revisions()->parse(array_replace(self::EVENT, $changes));
    }

    public static function invalidFields(): array
    {
        return [
            'uppercase source' => [['external_source' => 'ERP']],
            'source punctuation' => [['external_source' => 'erp/one']],
            'source too long' => [['external_source' => str_repeat('a', 33)]],
            'empty source' => [['external_source' => '']],
            'source must be string' => [['external_source' => 12]],
            'external ID too long' => [['external_id' => str_repeat('a', 65)]],
            'external ID whitespace' => [['external_id' => ' contract']],
            'external ID uppercase' => [['external_id' => 'Contract']],
            'invalid website' => [['website_id' => '0']],
            'zero revision' => [['revision' => '0']],
            'revision overflow' => [['revision' => '4294967296']],
            'unknown operation' => [['operation' => 'delete']],
            'unexpected field' => [['actor_id' => 999]],
            'revoke cannot include terms' => [['operation' => 'revoke']],
            'invalid price' => [['price_value' => '-1']],
        ];
    }
}
