<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Import;

use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use KramKit\CustomerSpecificPricing\Model\Import\AdminBatchWorkflow;
use KramKit\CustomerSpecificPricing\Model\Import\AdminUpload;
use KramKit\CustomerSpecificPricing\Model\Import\BatchUndo;
use KramKit\CustomerSpecificPricing\Model\Import\CsvReader;
use KramKit\CustomerSpecificPricing\Model\Import\Importer;
use KramKit\CustomerSpecificPricing\Model\Import\ImportException;
use Magento\Backend\Model\Auth;
use Magento\Backend\Model\Session;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Session\Storage;
use PHPUnit\Framework\TestCase;

final class AdminBatchWorkflowTest extends TestCase
{
    private const BATCH = '0123456789abcdef0123456789abcdef';
    private const ACTOR = 17;
    private const FILE = ['name' => 'regional-prices.csv'];
    private Session $session;
    private DataObject $user;
    private Auth $auth;
    private AdminUpload $upload;
    private Importer $importer;
    private BatchUndo $undo;
    private string $path;

    protected function setUp(): void
    {
        $this->session = (new \ReflectionClass(Session::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($this->session, 'storage'))->setValue($this->session, new Storage());
        $this->user = new DataObject(['id' => self::ACTOR]);
        $this->auth = $this->createStub(Auth::class);
        $this->auth->method('getUser')->willReturn($this->user);
        $this->upload = $this->createStub(AdminUpload::class);
        $this->importer = $this->createStub(Importer::class);
        $this->undo = $this->createStub(BatchUndo::class);
        $path = tempnam(sys_get_temp_dir(), 'pricing-');
        self::assertNotFalse($path);
        $this->path = $path;
        file_put_contents($path, implode(',', CsvReader::HEADERS) . "\n1,12,PART,USD,1,fixed,10,,,\n");
    }

    protected function tearDown(): void
    {
        unlink($this->path);
    }

    public function testReviewedImportPassesTheExactDigestAndAuthenticatedActorToApply(): void
    {
        $this->upload = $this->createMock(AdminUpload::class);
        $this->importer = $this->createMock(Importer::class);
        $digest = hash_file('sha256', $this->path);
        $preview = ['count' => 1, 'sample' => (new CsvReader())->read($this->path)];
        $this->upload->expects(self::exactly(2))->method('getPath')->with(self::FILE)->willReturn($this->path);
        $this->importer->expects(self::once())->method('preview')->with($this->path, self::ACTOR, $digest)
            ->willReturn($preview);
        $this->importer->expects(self::once())->method('import')->with($this->path, true, self::ACTOR, $digest)
            ->willReturn(1);
        $this->importer->method('getBatchId')->willReturn(self::BATCH);

        $workflow = $this->workflow();
        $workflow->previewImport(self::FILE);
        $review = $workflow->getImportReview();
        self::assertSame($preview['sample'], $review['sample']);
        self::assertStringNotContainsString($this->path, serialize($this->session->getData()));
        self::assertSame(['batch_id' => self::BATCH, 'count' => 1], $workflow->applyImport(self::FILE, $review['token'], '1'));
        self::assertNull($workflow->getImportReview());
    }

    public function testChangedUploadedBytesFailBeforeStartingImportTransaction(): void
    {
        $this->upload->method('getPath')->willReturn($this->path);
        $this->importer->method('preview')->willReturn(['count' => 1, 'sample' => []]);
        $this->workflow()->previewImport(self::FILE);
        $token = $this->workflow()->getImportReview()['token'];

        file_put_contents($this->path, "\r\n", FILE_APPEND);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        $importer = new Importer(new CsvReader(), $this->createStub(AgreementManager::class), $resource);
        $workflow = $this->workflow($importer);
        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('differs from the reviewed upload');
        $workflow->applyImport(self::FILE, $token, '1');
    }

    public function testImportRequiresOwnedCurrentReviewAndExplicitConfirmation(): void
    {
        $this->upload = $this->createMock(AdminUpload::class);
        $this->importer = $this->createMock(Importer::class);
        $this->upload->expects(self::once())->method('getPath')->willReturn($this->path);
        $this->importer->expects(self::never())->method('import');
        $this->importer->method('preview')->willReturn(['count' => 1, 'sample' => []]);
        $workflow = $this->workflow();
        $workflow->previewImport(self::FILE);
        $token = $workflow->getImportReview()['token'];

        $this->assertRejected(fn () => $workflow->applyImport(self::FILE, $token, ''), 'Confirm');
        $this->assertRejected(fn () => $workflow->applyImport(self::FILE, ['bad'], '1'), 'preview');
        $this->user->setId(self::ACTOR + 1);
        $this->assertRejected(fn () => $workflow->applyImport(self::FILE, $token, '1'), 'preview');
        self::assertNull($workflow->getImportReview());
    }

    public function testUndoConfirmationUsesOnlyTheReviewedBatchAndConsumesItsReview(): void
    {
        $this->undo = $this->createMock(BatchUndo::class);
        $calls = [];
        $this->undo->expects(self::exactly(2))->method('undo')->willReturnCallback(
            static function (string $id, bool $apply = false, int $actor = 0) use (&$calls): int {
                $calls[] = [$id, $apply, $actor];
                return 3;
            }
        );
        $workflow = $this->workflow();
        $workflow->previewUndo(self::BATCH);
        $token = $workflow->getUndoReview()['token'];
        $this->assertRejected(fn () => $workflow->applyUndo('replaced-token', '1'), 'preview');
        self::assertSame(['batch_id' => self::BATCH, 'count' => 3], $workflow->applyUndo($token, '1'));
        $this->assertRejected(fn () => $workflow->applyUndo($token, '1'), 'preview');
        self::assertSame([[self::BATCH, false, 0], [self::BATCH, true, self::ACTOR]], $calls);
    }

    public function testExpiredUndoCannotBeApplied(): void
    {
        $this->undo = $this->createMock(BatchUndo::class);
        $this->undo->expects(self::once())->method('undo')->with(self::BATCH)->willReturn(3);
        $workflow = $this->workflow();
        $workflow->previewUndo(self::BATCH);
        $token = $workflow->getUndoReview()['token'];
        foreach ($this->session->getData() as $key => $value) {
            if (is_array($value) && ($value['token'] ?? null) === $token) {
                $this->session->setData($key, array_replace($value, ['expires_at' => time() - 1]));
            }
        }
        $this->assertRejected(fn () => $workflow->applyUndo($token, '1'), 'expired');
        self::assertNull($workflow->getUndoReview());
    }

    public function testUploadRejectsPathThatPhpDidNotReceive(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('verified as an upload');
        (new AdminUpload())->getPath(['error' => UPLOAD_ERR_OK, 'tmp_name' => $this->path]);
    }

    private function workflow(?Importer $importer = null): AdminBatchWorkflow
    {
        return new AdminBatchWorkflow($this->upload, $importer ?? $this->importer, $this->undo, $this->auth, $this->session);
    }

    private function assertRejected(callable $operation, string $message): void
    {
        try {
            $operation();
            self::fail('Expected the operation to be rejected.');
        } catch (LocalizedException $error) {
            self::assertStringContainsString($message, $error->getMessage());
        }
    }
}
