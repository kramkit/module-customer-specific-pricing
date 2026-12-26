<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Import;

use KramKit\CustomerSpecificPricing\Console\Command\ImportCommand;
use KramKit\CustomerSpecificPricing\Model\Import\Importer;
use KramKit\CustomerSpecificPricing\Model\Import\ImportException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class ImportCommandTest extends TestCase
{
    public function testDefaultsToValidation(): void
    {
        $importer = $this->createMock(Importer::class);
        $importer->expects(self::once())->method('import')->with('/tmp/prices.csv', false)->willReturn(2);
        $tester = new CommandTester(new ImportCommand($importer));
        self::assertSame(0, $tester->execute(['file' => '/tmp/prices.csv']));
        self::assertStringContainsString('Validated 2 new agreements. All writes were rolled back.', $tester->getDisplay());
    }

    public function testApplyRequiresExplicitFlag(): void
    {
        $importer = $this->createMock(Importer::class);
        $importer->expects(self::once())->method('import')->with('/tmp/prices.csv', true)->willReturn(2);
        $tester = new CommandTester(new ImportCommand($importer));
        self::assertSame(0, $tester->execute(['file' => '/tmp/prices.csv', '--apply' => true]));
        self::assertSame("Applied 2 new agreements.\n", $tester->getDisplay());
    }

    public function testPrintsSafeFailureWithoutAStackTrace(): void
    {
        $importer = $this->createMock(Importer::class);
        $importer->expects(self::once())->method('import')->willThrowException(new ImportException('Row 4: invalid date.'));
        $tester = new CommandTester(new ImportCommand($importer));
        self::assertSame(1, $tester->execute(['file' => '/tmp/prices.csv']));
        self::assertSame("Row 4: invalid date.\n", $tester->getDisplay());
    }

    public function testPrintsCommittedBatchId(): void
    {
        $batchId = str_repeat('ab', 16);
        $importer = $this->createMock(Importer::class);
        $importer->expects(self::once())->method('import')->with('/tmp/prices.csv', true)->willReturn(2);
        $importer->expects(self::once())->method('getBatchId')->willReturn($batchId);
        $tester = new CommandTester(new ImportCommand($importer));
        self::assertSame(0, $tester->execute(['file' => '/tmp/prices.csv', '--apply' => true]));
        self::assertSame("Applied 2 new agreements.\nBatch ID: " . $batchId . "\n", $tester->getDisplay());
    }

    public function testHidesUnexpectedErrorsEvenInVerboseMode(): void
    {
        $importer = $this->createMock(Importer::class);
        $importer->expects(self::once())->method('import')->willThrowException(new \RuntimeException('private SQL'));
        $tester = new CommandTester(new ImportCommand($importer));
        self::assertSame(1, $tester->execute(['file' => '/tmp/prices.csv'], ['verbosity' => 256]));
        self::assertSame("Import failed because of an internal error.\n", $tester->getDisplay());
    }
}
