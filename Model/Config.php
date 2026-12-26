<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

class Config
{
    public function __construct(private readonly ScopeConfigInterface $scopeConfig)
    {
    }

    public function isEnabled(int $storeId): bool
    {
        return $this->scopeConfig->isSetFlag(
            'kramkit_customer_pricing/general/enabled',
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function isCatalogPricesEnabled(int $storeId): bool
    {
        return $storeId > 0 && $this->isEnabled($storeId) && $this->scopeConfig->isSetFlag(
            'kramkit_customer_pricing/general/catalog_prices',
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function isPriceBookEnabled(int $storeId): bool
    {
        return $storeId > 0 && $this->isEnabled($storeId) && $this->scopeConfig->isSetFlag(
            'kramkit_customer_pricing/general/price_book',
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function isQuickOrderEnabled(int $storeId): bool
    {
        return $this->isPriceBookEnabled($storeId) && $this->scopeConfig->isSetFlag(
            'kramkit_customer_pricing/general/quick_order',
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }
}
