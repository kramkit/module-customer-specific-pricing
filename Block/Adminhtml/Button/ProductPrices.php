<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Block\Adminhtml\Button;

use KramKit\CustomerSpecificPricing\Model\Pricing\Eligibility;
use Magento\Backend\Model\UrlInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Registry;
use Magento\Framework\View\Element\UiComponent\Control\ButtonProviderInterface;

class ProductPrices implements ButtonProviderInterface
{
    public function __construct(
        private readonly Registry $registry,
        private readonly AuthorizationInterface $authorization,
        private readonly UrlInterface $url,
        private readonly Eligibility $eligibility
    ) {
    }

    public function getButtonData(): array
    {
        if (!$this->authorization->isAllowed('KramKit_CustomerSpecificPricing::view')) {
            return [];
        }
        $product = $this->registry->registry('current_product');
        if (!$product instanceof Product || (int)$product->getId() <= 0 || !$this->eligibility->supports($product)) {
            return [];
        }
        $sku = (string)$product->getSku();
        if ($sku === '') {
            return [];
        }
        $url = $this->url->getUrl('customerpricing/agreement/index', ['_query' => ['sku' => $sku]]);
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
