<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Console\Command;

use KramKit\CustomerSpecificPricing\Model\Import\Importer;
use KramKit\CustomerSpecificPricing\Model\Import\ImportException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class ImportCommand extends Command
{
    public function __construct(private readonly Importer $importer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:customer-pricing:import')
            ->setDescription('Validate new customer pricing agreements, or apply the entire CSV atomically.')
            ->addArgument('file', InputArgument::REQUIRED, 'Readable local UTF-8 CSV file, up to 5 MiB and 10000 data rows')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Commit all agreements. Otherwise roll back after full validation')
            ->setHelp('See docs/import.md for exact columns. Default validation executes all writes and rolls them back. '
                . 'Auto-increment gaps are possible. Existing agreements are never updated. CLI actor ID is 0.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $apply = (bool)$input->getOption('apply');
            $count = $this->importer->import((string)$input->getArgument('file'), $apply);
            $output->writeln(sprintf(
                $apply ? 'Applied %d new agreements.' : 'Validated %d new agreements. All writes were rolled back.',
                $count
            ), OutputInterface::OUTPUT_RAW);
            $batchId = $apply ? $this->importer->getBatchId() : null;
            if ($batchId !== null) {
                $output->writeln('Batch ID: ' . $batchId, OutputInterface::OUTPUT_RAW);
            }
            return 0;
        } catch (ImportException $error) {
            $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);
            return 1;
        } catch (\Throwable) {
            $output->writeln('Import failed because of an internal error.', OutputInterface::OUTPUT_RAW);
            return 1;
        }
    }
}
