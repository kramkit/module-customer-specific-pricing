<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Reminder;

use KramKit\CustomerSpecificPricing\Model\Reminder\Config\RecipientAddress;
use Magento\Framework\App\Area;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Mail\Template\TransportBuilderFactory;
use Magento\Framework\Translate\Inline\StateInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;

class Mailer
{
    private const TEMPLATE = 'kramkit_customer_pricing_price_expirations';

    public function __construct(
        private readonly StoreManagerInterface $storeManager,
        private readonly TransportBuilderFactory $transportBuilderFactory,
        private readonly StateInterface $inlineTranslation
    ) {
    }

    /**
     * @param array{
     *     counts: array{manual: int, external: int, shared: int, total: int},
     *     as_of: string,
     *     cutoff: string,
     *     earliest: string
     * } $summary
     */
    public function send(int $websiteId, string $recipient, int $days, array $summary): void
    {
        $address = RecipientAddress::normalize($recipient);
        if ($address === null || $address === '') {
            throw new LocalizedException(__('Enter a single email address for the price expiration digest.'));
        }

        /** @var Website $website */
        $website = $this->storeManager->getWebsite($websiteId);
        $storeId = (int)$website->getDefaultStore()?->getId();
        if ($storeId <= 0) {
            throw new LocalizedException(__('The price expiration digest website needs a default store view.'));
        }

        $counts = $summary['counts'];
        $templateVars = [
            'website_name' => $website->getName(),
            'days' => $days,
            'as_of' => $summary['as_of'],
            'cutoff' => $summary['cutoff'],
            'earliest' => $summary['earliest'],
            'manual_count' => $counts['manual'],
            'external_count' => $counts['external'],
            'shared_count' => $counts['shared'],
            'total_count' => $counts['total'],
        ];

        // Magento's template rendering handles suspension during store emulation.
        $inlineWasEnabled = $this->inlineTranslation->isEnabled();
        try {
            $this->inlineTranslation->disable();
            $this->transportBuilderFactory->create()
                ->setTemplateIdentifier(self::TEMPLATE)
                ->setTemplateOptions(['area' => Area::AREA_FRONTEND, 'store' => $storeId])
                ->setTemplateVars($templateVars)
                ->setFromByScope('general', $storeId)
                ->addTo($address)
                ->getTransport()
                ->sendMessage();
        } finally {
            if ($inlineWasEnabled) {
                $this->inlineTranslation->enable();
            } else {
                $this->inlineTranslation->disable();
            }
        }
    }
}
