<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Import;

use KramKit\CustomerSpecificPricing\Model\Import\CsvReader;
use KramKit\CustomerSpecificPricing\Model\Import\Exporter;
use KramKit\CustomerSpecificPricing\Model\Import\ImportException;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExporterTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'pricing-');
        self::assertNotFalse($path);
        unlink($path);
        mkdir($path, 0700);
        $this->directory = $path;
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') as $path) {
            unlink($path);
        }
        rmdir($this->directory);
    }

    public function testExportsCanonicalReusableCsvPrivatelyWithLiveSkuAndSelectedFilters(): void
    {
        $conditions = [];
        $row = $this->row(3);
        $row['sku'] = 'LIVE-SKU-東京';
        $row['reference'] = 'Reference, "A"';
        $exporter = $this->exporter([[$row]], $conditions);
        $path = $this->directory . '/export.csv';
        $batchId = str_repeat('ab', 16);
        self::assertSame(1, $exporter->export($path, '1', '12', $batchId));
        self::assertSame(0600, fileperms($path) & 0777);
        $contents = file_get_contents($path);
        self::assertStringStartsWith(implode(',', CsvReader::HEADERS) . "\n", $contents);
        $input = (new CsvReader())->read($path)[0]['input'];
        unset($row['agreement_id']);
        self::assertSame($row, $input);
        self::assertContains(['agreement.website_id = ?', 1], $conditions);
        self::assertContains(['agreement.customer_id = ?', 12], $conditions);
        self::assertContains(['agreement.batch_id = ?', $batchId], $conditions);
        self::assertContains(['agreement.revoked_at IS NULL', null], $conditions);
    }

    public function testPaginatesByIncreasingAgreementId(): void
    {
        $conditions = [];
        $page = [];
        for ($id = 1; $id <= Exporter::PAGE_SIZE; ++$id) {
            $page[] = $this->row($id);
        }
        $exporter = $this->exporter([$page, [$this->row(700)]], $conditions);
        $path = $this->directory . '/export.csv';
        self::assertSame(501, $exporter->export($path, '1'));
        self::assertContains(['agreement.agreement_id > ?', 0], $conditions);
        self::assertContains(['agreement.agreement_id > ?', 500], $conditions);
        self::assertCount(501, (new CsvReader())->read($path));
    }

    #[DataProvider('unsafeText')]
    public function testRejectsFormulaAndUnsupportedTextAndRemovesIncompleteFile(string $value): void
    {
        $conditions = [];
        $row = $this->row(2);
        $row['reference'] = $value;
        $exporter = $this->exporter([[$this->row(1), $row]], $conditions);
        $path = $this->directory . '/export.csv';
        try {
            $exporter->export($path, '1');
            self::fail('Expected unsafe CSV text to be rejected.');
        } catch (ImportException $error) {
            self::assertSame('Export row 3: unsafe spreadsheet formula prefix or unsupported text.', $error->getMessage());
        }
        self::assertFileDoesNotExist($path);
    }

    public static function unsafeText(): iterable
    {
        foreach (['=1+1', '+SUM(1)', '-1+1', '@SUM(1)', '  =1+1', "\xC2\xA0=1+1", "\xEF\xBB\xBF=1+1",
            "\t=1+1", "first\nsecond", "bad\x1b", "bad\xFF"] as $value) {
            yield [$value];
        }
    }

    public function testNeverOverwritesAnExistingDestination(): void
    {
        $path = $this->directory . '/export.csv';
        file_put_contents($path, 'existing merchant file');
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        try {
            (new Exporter($resource))->export($path, '1');
            self::fail('Expected exclusive creation to fail.');
        } catch (ImportException $error) {
            self::assertStringContainsString('never overwritten', $error->getMessage());
        }
        self::assertSame('existing merchant file', file_get_contents($path));
    }

    #[DataProvider('invalidInputs')]
    public function testRejectsInvalidFiltersAndNonlocalPathsBeforeDatabaseAccess(string $path, string $website, ?string $customer, ?string $batch): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        $this->expectException(ImportException::class);
        (new Exporter($resource))->export($path, $website, $customer, $batch);
    }

    public static function invalidInputs(): iterable
    {
        yield ['https://example.invalid/export.csv', '1', null, null];
        yield ['php://output', '1', null, null];
        yield ['file:///tmp/export.csv', '1', null, null];
        yield ["bad\0path", '1', null, null];
        yield ['', '1', null, null];
        yield ['', '', null, null];
        yield ['', '0', null, null];
        yield ['', '65536', null, null];
        yield ['', '1', '4294967296', null];
        yield ['', '1', '12', str_repeat('A', 32)];
    }

    public function testEmptySelectionWritesOnlyCanonicalHeader(): void
    {
        $conditions = [];
        $path = $this->directory . '/export.csv';
        self::assertSame(0, $this->exporter([[]], $conditions)->export($path, '1'));
        self::assertSame(implode(',', CsvReader::HEADERS) . "\n", file_get_contents($path));
    }

    public function testRemovesPartialFileOnDatabaseErrorWithoutExposingDetails(): void
    {
        $select = $this->createStub(Select::class);
        foreach (['from', 'joinInner', 'where', 'order', 'limit'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $adapter = $this->createMock(AdapterInterface::class);
        $adapter->method('select')->willReturn($select);
        $adapter->expects(self::once())->method('fetchAll')->willThrowException(new \RuntimeException('private SQL'));
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($adapter);
        $path = $this->directory . '/export.csv';
        try {
            (new Exporter($resource))->export($path, '1');
            self::fail('Expected an internal export failure.');
        } catch (ImportException $error) {
            self::assertSame('Export failed because of an internal error.', $error->getMessage());
        }
        self::assertFileDoesNotExist($path);
    }

    public function testInconsistentPaginationFailsAndRemovesPartialFile(): void
    {
        $conditions = [];
        $path = $this->directory . '/export.csv';
        try {
            $this->exporter([[$this->row(2), $this->row(1)]], $conditions)->export($path, '1');
            self::fail('Expected a nonincreasing agreement ID to fail.');
        } catch (ImportException $error) {
            self::assertStringContainsString('pagination was inconsistent', $error->getMessage());
        }
        self::assertFileDoesNotExist($path);
    }

    private function row(int $id): array
    {
        return [
            'website_id' => '1', 'customer_id' => '12', 'sku' => 'SKU', 'currency_code' => 'USD',
            'min_qty' => '1.0000', 'price_type' => 'fixed', 'price_value' => '9.5000',
            'starts_at' => null, 'ends_at' => null, 'reference' => null, 'agreement_id' => (string)$id
        ];
    }

    private function exporter(array $pages, array &$conditions): Exporter
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->expects(self::exactly(count($pages)))->method('joinInner')->with(
            ['product' => 'prefix_catalog_product_entity'], 'product.entity_id = agreement.product_id', ['sku']
        )->willReturnSelf();
        $select->method('where')->willReturnCallback(static function (string $condition, mixed $value = null) use (&$conditions, $select) {
            $conditions[] = [$condition, $value];
            return $select;
        });
        $select->method('order')->willReturnSelf();
        $select->method('limit')->willReturnSelf();
        $adapter = $this->createMock(AdapterInterface::class);
        $adapter->expects(self::exactly(count($pages)))->method('select')->willReturn($select);
        $adapter->expects(self::exactly(count($pages)))->method('fetchAll')->willReturnOnConsecutiveCalls(...$pages);
        $adapter->expects(self::never())->method('update');
        $adapter->expects(self::never())->method('beginTransaction');
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($adapter);
        $resource->method('getTableName')->willReturnCallback(static fn (string $name): string => 'prefix_' . $name);
        return new Exporter($resource);
    }
}
