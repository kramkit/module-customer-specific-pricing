<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Console\Command;

use KramKit\CustomerSpecificPricing\Model\Agreement\ExpiryReport;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class ExpiringCommand extends Command
{
    public function __construct(private readonly ExpiryReport $report)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:customer-pricing:expiring')
            ->setDescription('Print currently effective prices expiring in the selected UTC window as JSON lines.')
            ->addOption('website', null, InputOption::VALUE_REQUIRED, 'Required website ID')
            ->addOption('days', null, InputOption::VALUE_REQUIRED, 'Expiry window: 7, 30 or 90 days', '30')
            ->addOption('include-renewed', null, InputOption::VALUE_NONE, 'Include agreements with a current successor')
            ->setHelp('Example: bin/magento kramkit:customer-pricing:expiring --website=1 --days=30');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            foreach ($this->report->rows(
                $input->getOption('website'),
                $input->getOption('days'),
                (bool)$input->getOption('include-renewed')
            ) as $row) {
                $output->writeln(
                    json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    OutputInterface::OUTPUT_RAW
                );
            }
            return Command::SUCCESS;
        } catch (LocalizedException $error) {
            $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);
            return Command::INVALID;
        } catch (\Throwable) {
            $output->writeln('Expiry report failed because of an internal error.', OutputInterface::OUTPUT_RAW);
            return Command::FAILURE;
        }
    }
}
