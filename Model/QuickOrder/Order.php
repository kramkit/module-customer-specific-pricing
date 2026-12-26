<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\QuickOrder;

use KramKit\CustomerSpecificPricing\Model\Config;
use Magento\Checkout\Model\Session as Checkout;
use Magento\Customer\Model\Session;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\StoreManagerInterface;

/** One pending review per buyer session. Only an opaque one-use token goes back in the confirmation form. */
class Order
{
    private const KEY = 'kramkit_quick_order_review';
    private const LIFETIME = 900;

    public function __construct(
        private readonly Config $config,
        private readonly StoreManagerInterface $stores,
        private readonly Session $session,
        private readonly Checkout $checkout,
        private readonly Preview $preview,
        private readonly CartWriter $writer,
        private readonly Retry $retry
    ) {
    }

    public function review(int $customerId, array $lines): array
    {
        $storeId = $this->scope($customerId);
        $this->session->unsetData(self::KEY);
        $this->retry->clear();
        $quote = $this->checkout->getQuote();
        $result = $this->preview->build($customerId, $quote, $lines);
        $token = '';
        if ($result['targets']) {
            $token = bin2hex(random_bytes(32));
            $this->session->setData(self::KEY, [
                'buyer' => $customerId,
                'store' => $storeId,
                'quote' => (int)$quote->getId(),
                'expires' => time() + self::LIFETIME,
                'lines' => $lines,
                'digest' => $this->digest($result),
                'token' => $token,
            ]);
        }
        return ['review' => $result['review'], 'token' => $token];
    }

    public function confirm(int $customerId, string $token): void
    {
        $storeId = $this->scope($customerId);
        $draft = $this->session->getData(self::KEY);
        if (!is_array($draft) || $draft['buyer'] !== $customerId || $draft['store'] !== $storeId
            || !hash_equals($draft['token'], $token)
        ) {
            throw new LocalizedException(__('Review your quick order again.'));
        }
        $this->session->unsetData(self::KEY);
        if ($draft['expires'] <= time()) {
            throw new LocalizedException(__('Your quick order review expired.'));
        }

        try {
            $this->writer->commit($customerId, $draft['quote'], function (Quote $quote) use ($draft, $customerId): array {
                $result = $this->preview->build($customerId, $quote, $draft['lines']);
                if (!$result['targets'] || $draft['expires'] <= time() || $draft['digest'] !== $this->digest($result)) {
                    throw new LocalizedException(__('Review your items again. The cart or offer has changed.'));
                }
                return $result['targets'];
            });
        } catch (\Throwable $exception) {
            $this->retry->remember($customerId, $storeId, $draft['lines']);
            throw $exception;
        }
    }

    private function scope(int $customerId): int
    {
        $id = (int)$this->stores->getStore()->getId();
        if ($customerId < 1 || !$this->config->isQuickOrderEnabled($id)
            || !$this->session->isLoggedIn() || (int)$this->session->getCustomerId() !== $customerId
        ) {
            throw new LocalizedException(__('Quick order is unavailable for this account.'));
        }
        return $id;
    }

    private function digest(array $result): string
    {
        return hash('sha256', json_encode($result, JSON_THROW_ON_ERROR));
    }
}
