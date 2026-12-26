<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Console\Command;

use KramKit\CustomerSpecificPricing\Model\Import\Exporter;
use KramKit\CustomerSpecificPricing\Model\Import\ImportException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class ExportCommand extends Command
{
    public function __construct(private readonly Exporter $exporter)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:customer-pricing:export')
            ->setDescription('Export nonrevoked website agreements to a new private reusable CSV file.')
            ->addArgument('file', InputArgument::REQUIRED, 'New local destination file; existing files are never overwritten')
            ->addOption('website', null, InputOption::VALUE_REQUIRED, 'Required website ID')
            ->addOption('customer', null, InputOption::VALUE_REQUIRED, 'Optional customer ID filter')
            ->addOption('batch', null, InputOption::VALUE_REQUIRED, 'Optional applied import batch ID filter')
            ->setHelp('Exports live product SKUs and canonical import headers, including future and expired nonrevoked agreements. '
                . 'Unsafe spreadsheet formula prefixes fail the export and remove its incomplete file.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $count = $this->exporter->export(
                (string)$input->getArgument('file'),
                (string)$input->getOption('website'),
                $input->getOption('customer'),
                $input->getOption('batch')
            );
            $output->writeln(sprintf('Exported %d agreements to the new private CSV file.', $count), OutputInterface::OUTPUT_RAW);
            return 0;
        } catch (ImportException $error) {
            $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);
            return 1;
        } catch (\Throwable) {
            $output->writeln('Export failed because of an internal error.', OutputInterface::OUTPUT_RAW);
            return 1;
        }
    }
}
