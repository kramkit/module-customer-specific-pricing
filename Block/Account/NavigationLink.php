<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Block\Account;

use KramKit\CustomerSpecificPricing\Model\Config;
use Magento\Customer\Block\Account\SortLink;
use Magento\Framework\App\DefaultPathInterface;
use Magento\Framework\View\Element\Template\Context;

class NavigationLink extends SortLink
{
    public function __construct(
        Context $context,
        DefaultPathInterface $defaultPath,
        private readonly Config $config,
        array $data = []
    ) {
        parent::__construct($context, $defaultPath, $data);
    }

    protected function _toHtml(): string
    {
        return $this->config->isPriceBookEnabled((int)$this->_storeManager->getStore()->getId()) ? parent::_toHtml() : '';
    }
}
