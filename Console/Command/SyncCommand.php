<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Console\Command;

use KramKit\CustomerSpecificPricing\Model\Sync\ContractWriter;
use KramKit\CustomerSpecificPricing\Model\Sync\DeliveryFile;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class SyncCommand extends Command
{
    public function __construct(private readonly ContractWriter $writer, private readonly DeliveryFile $reader)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:customer-pricing:sync')
            ->setDescription('Preview an ERP JSON Lines delivery or apply its revisions in one transaction.')
            ->addArgument('file', InputArgument::REQUIRED, 'Local JSON Lines file of up to 1000 events and 2 MiB')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Commit the complete delivery after validation');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $apply = (bool)$input->getOption('apply');
            $events = $this->reader->read((string)$input->getArgument('file'));
            $results = $this->writer->deliver($events, $apply);
            $summary = ['committed' => $apply, 'accepted' => 0, 'replayed' => 0];
            foreach ($results as $receipt) {
                ++$summary[$receipt->getResult() === 'replayed' ? 'replayed' : 'accepted'];
            }
            $output->writeln(json_encode($summary, JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
            return Command::SUCCESS;
        } catch (LocalizedException $error) {
            $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);
        } catch (\Throwable) {
            $output->writeln('Delivery failed. Check database health and the latest accepted revisions before retrying.');
        }
        return Command::FAILURE;
    }
}
