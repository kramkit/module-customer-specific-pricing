<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Console\Command;

use KramKit\CustomerSpecificPricing\Model\Reminder\Digest;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class ReminderCommand extends Command
{
    public function __construct(private readonly Digest $digest)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:customer-pricing:reminder')
            ->setDescription('Preview the website expiration digest and last delivery attempt without sending email.')
            ->addOption('website', null, InputOption::VALUE_REQUIRED, 'Required website ID');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = $input->getOption('website');
        if (!is_string($id) || !preg_match('/\A[1-9][0-9]{0,4}\z/', $id) || (int)$id > 65535) {
            $output->writeln('Enter a valid positive website ID.');
            return Command::INVALID;
        }
        try {
            $result = $this->digest->preview((int)$id);
            $output->writeln(json_encode($result, JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
            return Command::SUCCESS;
        } catch (\Magento\Framework\Exception\LocalizedException) {
            $output->writeln('Check the website and its expiration reminder settings.');
            return Command::INVALID;
        } catch (\Throwable) {
            $output->writeln('The expiration reminder preview failed.');
            return Command::FAILURE;
        }
    }
}
