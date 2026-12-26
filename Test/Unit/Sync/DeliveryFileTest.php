<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Sync;

use KramKit\CustomerSpecificPricing\Model\Sync\DeliveryFile;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DeliveryFileTest extends TestCase
{
    private function readContents(string $contents): array
    {
        $path = tempnam(sys_get_temp_dir(), 'pricing-test-');
        if ($path === false) {
            self::fail('Could not create a temporary file.');
        }
        try {
            file_put_contents($path, $contents);
            return (new DeliveryFile())->read($path);
        } finally {
            unlink($path);
        }
    }

    public function testReadsObjectsWithCrLfAndOptionalFinalNewline(): void
    {
        self::assertSame(
            [['operation' => 'revoke', 'revision' => 1], ['operation' => 'upsert', 'sku' => '東京']],
            $this->readContents("{\"operation\":\"revoke\",\"revision\":1}\r\n{\"operation\":\"upsert\",\"sku\":\"東京\"}")
        );
        self::assertSame([['revision' => 1]], $this->readContents("{\"revision\":1}\n"));
    }

    #[DataProvider('invalidContents')]
    public function testRejectsMalformedOrNonObjectLines(string $contents): void
    {
        $this->expectException(LocalizedException::class);
        $this->readContents($contents);
    }

    public static function invalidContents(): array
    {
        return [
            'empty file' => [''],
            'blank line' => ["{\"a\":1}\n\n{\"b\":2}"],
            'malformed JSON' => ['{"a":'],
            'array' => ['[{"a":1}]'],
            'scalar' => ['42'],
            'null' => ['null'],
            'invalid UTF-8' => ["{\"a\":\"\xFF\"}"],
            'excessive nesting' => ['{"a":{"b":{"c":{"d":1}}}}'],
        ];
    }

    public function testRejectsUrlsWrappersAndInvalidPaths(): void
    {
        foreach (['', "bad\0path", 'https://example.test/delivery.jsonl', 'file:///etc/hosts', 'php://input', 'data://text/plain,{}'] as $path) {
            try {
                (new DeliveryFile())->read($path);
                self::fail('Expected an invalid path to be rejected.');
            } catch (LocalizedException $error) {
                self::assertNotEmpty($error->getMessage());
            }
        }
    }

    public function testEnforcesEventCountLimit(): void
    {
        $lines = array_fill(0, 1000, '{"revision":1}');
        self::assertCount(1000, $this->readContents(implode("\n", $lines) . "\n"));
        $this->expectException(LocalizedException::class);
        $this->readContents(implode("\n", [...$lines, '{"revision":2}']));
    }

    public function testEnforcesByteLimit(): void
    {
        $limit = 2097152;
        $contents = '{"x":"' . str_repeat('a', $limit - strlen('{"x":""}')) . '"}';
        self::assertSame($limit, strlen($contents));
        self::assertCount(1, $this->readContents($contents));
        $this->expectException(LocalizedException::class);
        $this->readContents($contents . ' ');
    }
}
