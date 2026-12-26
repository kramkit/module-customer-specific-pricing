<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Console\Command;

use KramKit\CustomerSpecificPricing\Model\Import\BatchUndo;
use KramKit\CustomerSpecificPricing\Model\Import\ImportException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class UndoCommand extends Command
{
    public function __construct(private readonly BatchUndo $undo)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:customer-pricing:undo')
            ->setDescription('Preview or atomically revoke an unchanged CSV import batch.')
            ->addArgument('batch-id', InputArgument::REQUIRED, 'Applied import batch ID: 32 lowercase hexadecimal characters')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Revoke the entire eligible batch; otherwise preview without writes')
            ->setHelp('A batch with missing, revoked or replaced members cannot be undone. CLI revocation actor ID is 0.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $apply = (bool)$input->getOption('apply');
            $count = $this->undo->undo((string)$input->getArgument('batch-id'), $apply);
            $output->writeln(sprintf(
                $apply ? 'Revoked %d batch agreements.' : 'Preview: %d batch agreements would be revoked. Use --apply to confirm.',
                $count
            ), OutputInterface::OUTPUT_RAW);
            return 0;
        } catch (ImportException $error) {
            $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);
            return 1;
        } catch (\Throwable) {
            $output->writeln('Undo failed because of an internal error.', OutputInterface::OUTPUT_RAW);
            return 1;
        }
    }
}
