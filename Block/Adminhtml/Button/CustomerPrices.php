<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Block\Adminhtml\Button;

use Magento\Backend\Model\UrlInterface;
use Magento\Customer\Controller\RegistryConstants;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Registry;
use Magento\Framework\View\Element\UiComponent\Control\ButtonProviderInterface;

class CustomerPrices implements ButtonProviderInterface
{
    public function __construct(
        private readonly Registry $registry,
        private readonly AuthorizationInterface $authorization,
        private readonly UrlInterface $url
    ) {
    }

    public function getButtonData(): array
    {
        if (!$this->authorization->isAllowed('KramKit_CustomerSpecificPricing::view')) {
            return [];
        }
        $id = (int)$this->registry->registry(RegistryConstants::CURRENT_CUSTOMER_ID);
        if ($id <= 0) {
            return [];
        }
        $url = $this->url->getUrl('customerpricing/agreement/index', ['_query' => ['customer_id' => $id]]);
        return [
            'label' => __('Customer Prices'),
            'class' => 'action-secondary',
            'sort_order' => 45,
            'on_click' => 'location.href = ' . json_encode(
                $url, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR
            ) . ';',
        ];
    }
}
