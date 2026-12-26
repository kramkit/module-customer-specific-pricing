<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Console\Command;

use KramKit\CustomerSpecificPricing\Model\Pricing\Simulator;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class ExplainCommand extends Command
{
    public function __construct(private readonly Simulator $simulator, private readonly State $state)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:customer-pricing:explain')
            ->setDescription('Simulate one unit price in website base currency, before cart rules and display tax.')
            ->addArgument('store', InputArgument::REQUIRED, 'Store view ID')
            ->addArgument('customer', InputArgument::REQUIRED, 'Customer ID')
            ->addArgument('sku', InputArgument::REQUIRED, 'Exact product SKU')
            ->addArgument('quantity', InputArgument::OPTIONAL, 'Line quantity', '1');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $store = $input->getArgument('store');
        $customer = $input->getArgument('customer');
        if (!ctype_digit($store) || !ctype_digit($customer)) {
            $output->writeln('<error>Enter numeric store and customer IDs.</error>');
            return Command::INVALID;
        }
        try {
            $result = $this->state->emulateAreaCode(Area::AREA_FRONTEND, [$this->simulator, 'run'], [
                (int)$store, (int)$customer, $input->getArgument('sku'), $input->getArgument('quantity')
            ]);
            $output->writeln(json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), OutputInterface::OUTPUT_RAW);
            return Command::SUCCESS;
        } catch (LocalizedException $error) {
            $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);
            return Command::FAILURE;
        }
    }
}
