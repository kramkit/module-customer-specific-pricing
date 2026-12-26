<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Observer;

use KramKit\CustomerSpecificPricing\Model\Config;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Store\Model\StoreManagerInterface;

class AddCatalogPriceLayout implements ObserverInterface
{
    private const HANDLES = [
        'catalog_product_view' => 'kramkit_customer_pricing_product',
        'catalog_category_view' => 'kramkit_customer_pricing_category',
        'catalogsearch_result_index' => 'kramkit_customer_pricing_search',
    ];

    public function __construct(
        private readonly Config $config,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    public function execute(Observer $observer): void
    {
        $action = $observer->getData('full_action_name');
        if (!isset(self::HANDLES[$action])) {
            return;
        }

        $update = $observer->getData('layout')->getUpdate();
        if (!in_array($action, $update->getHandles(), true)) {
            return;
        }

        if ($this->config->isCatalogPricesEnabled((int)$this->storeManager->getStore()->getId())) {
            $update->addHandle(self::HANDLES[$action]);
        }
    }
}
