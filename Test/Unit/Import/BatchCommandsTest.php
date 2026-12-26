<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Import;

use KramKit\CustomerSpecificPricing\Console\Command\ExportCommand;
use KramKit\CustomerSpecificPricing\Console\Command\UndoCommand;
use KramKit\CustomerSpecificPricing\Model\Import\BatchUndo;
use KramKit\CustomerSpecificPricing\Model\Import\Exporter;
use KramKit\CustomerSpecificPricing\Model\Import\ImportException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class BatchCommandsTest extends TestCase
{
    public function testUndoDefaultsToReadOnlyPreview(): void
    {
        $id = str_repeat('ab', 16);
        $undo = $this->createMock(BatchUndo::class);
        $undo->expects(self::once())->method('undo')->with($id, false)->willReturn(3);
        $tester = new CommandTester(new UndoCommand($undo));
        self::assertSame(0, $tester->execute(['batch-id' => $id]));
        self::assertSame("Preview: 3 batch agreements would be revoked. Use --apply to confirm.\n", $tester->getDisplay());
    }

    public function testUndoRequiresExplicitApplyAndOutputsAffectedCount(): void
    {
        $id = str_repeat('ab', 16);
        $undo = $this->createMock(BatchUndo::class);
        $undo->expects(self::once())->method('undo')->with($id, true)->willReturn(3);
        $tester = new CommandTester(new UndoCommand($undo));
        self::assertSame(0, $tester->execute(['batch-id' => $id, '--apply' => true]));
        self::assertSame("Revoked 3 batch agreements.\n", $tester->getDisplay());
    }

    public function testExportPassesSelectedFiltersAndOutputsOnlyCount(): void
    {
        $id = str_repeat('ab', 16);
        $exporter = $this->createMock(Exporter::class);
        $exporter->expects(self::once())->method('export')->with('/tmp/export.csv', '1', '12', $id)->willReturn(3);
        $tester = new CommandTester(new ExportCommand($exporter));
        self::assertSame(0, $tester->execute([
            'file' => '/tmp/export.csv', '--website' => '1', '--customer' => '12', '--batch' => $id
        ]));
        self::assertSame("Exported 3 agreements to the new private CSV file.\n", $tester->getDisplay());
    }

    public function testExportPrintsSafeFailure(): void
    {
        $exporter = $this->createMock(Exporter::class);
        $exporter->expects(self::once())->method('export')->willThrowException(new ImportException('Unsafe CSV text.'));
        $tester = new CommandTester(new ExportCommand($exporter));
        self::assertSame(1, $tester->execute(['file' => '/tmp/export.csv', '--website' => '1']));
        self::assertSame("Unsafe CSV text.\n", $tester->getDisplay());
    }

    public function testUndoHidesUnexpectedDatabaseErrors(): void
    {
        $undo = $this->createMock(BatchUndo::class);
        $undo->expects(self::once())->method('undo')->willThrowException(new \RuntimeException('private SQL'));
        $tester = new CommandTester(new UndoCommand($undo));
        self::assertSame(1, $tester->execute(['batch-id' => str_repeat('ab', 16)], ['verbosity' => 256]));
        self::assertSame("Undo failed because of an internal error.\n", $tester->getDisplay());
    }
}
