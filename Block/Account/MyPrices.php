<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Block\Account;

use DateTimeImmutable;
use DateTimeZone;
use Magento\Catalog\Helper\Data as CatalogHelper;
use Magento\Catalog\Model\Product;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Locale\ResolverInterface;
use Magento\Framework\Phrase;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\Url\EncoderInterface;
use Magento\Framework\View\Element\Template;
use Magento\Store\Model\ScopeInterface;
use Magento\Tax\Model\Config as TaxConfig;
use NumberFormatter;

class MyPrices extends Template
{
    private const PATH = 'kramkitpricing/account/index';

    private ?array $book = null;
    private string $sku = '';
    private int $after = 0;
    private bool $queryError = false;
    private ?NumberFormatter $quantityFormatter = null;
    private array $review = [];
    private string $reviewSheet = '';
    private string $reviewToken = '';
    private string $reviewError = '';
    private string $retrySheet = '';

    public function __construct(
        Template\Context $context,
        private readonly CatalogHelper $catalog,
        private readonly PriceCurrencyInterface $currency,
        private readonly TaxConfig $tax,
        private readonly ResolverInterface $locale,
        private readonly FormKey $formKey,
        private readonly EncoderInterface $urlEncoder,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function setBook(array $book, string $sku, int $after): void
    {
        $this->book = $book;
        $this->sku = $sku;
        $this->after = $after;
    }

    public function setQueryError(): void
    {
        $this->queryError = true;
    }

    public function hasQueryError(): bool
    {
        return $this->queryError;
    }

    public function getBook(): ?array
    {
        return $this->book;
    }

    public function getSku(): string
    {
        return $this->sku;
    }

    public function getAfter(): int
    {
        return $this->after;
    }

    public function isQuickOrderEnabled(): bool
    {
        return $this->_scopeConfig->isSetFlag(
            'kramkit_customer_pricing/general/quick_order',
            ScopeInterface::SCOPE_STORE,
            (int)$this->_storeManager->getStore()->getId()
        );
    }

    public function setReview(array $review, string $sheet, string $token, string $error): void
    {
        $this->review = $review;
        $this->reviewSheet = $sheet;
        $this->reviewToken = $token;
        $this->reviewError = $error;
    }

    public function getReview(): array
    {
        return $this->review;
    }

    public function getReviewSheet(): string
    {
        return $this->reviewSheet;
    }

    public function getReviewToken(): string
    {
        return $this->reviewToken;
    }

    public function getReviewError(): string
    {
        return $this->reviewError;
    }

    public function setRetrySheet(string $sheet): void
    {
        $this->retrySheet = $sheet;
    }

    public function getRetrySheet(): string
    {
        return $this->retrySheet;
    }

    public function getAccountUrl(): string
    {
        return $this->getUrl(self::PATH, ['_nosid' => true]);
    }

    public function getPageUrl(int $after): string
    {
        return $this->getUrl(self::PATH, ['_query' => [
            'sku' => $this->sku,
            'qty' => $this->book['quantity'] ?? '1',
            'after' => $after,
        ]]);
    }

    public function getBreakUrl(string $sku, string $quantity): string
    {
        return $this->getUrl(self::PATH, ['_query' => ['sku' => $sku, 'qty' => $quantity]]);
    }

    public function getCartReturn(): string
    {
        return $this->urlEncoder->encode($this->getPageUrl($this->after));
    }

    public function getFormKey(): string
    {
        return $this->formKey->getFormKey();
    }

    public function formatQuantity(string $quantity): string
    {
        if ($this->quantityFormatter === null) {
            $this->quantityFormatter = new NumberFormatter($this->locale->getLocale(), NumberFormatter::DECIMAL);
            $this->quantityFormatter->setAttribute(NumberFormatter::GROUPING_USED, 0);
            $this->quantityFormatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, 4);
        }

        $formatted = $this->quantityFormatter->format((float)$quantity);
        return $formatted === false ? $quantity : $formatted;
    }

    public function formatReviewAmount(string $amount): string
    {
        if (!preg_match('/\A([0-9]+)(?:\.([0-9]{1,4}))?\z/', $amount, $parts)) {
            return $amount;
        }

        return $parts[1] . '.' . str_pad($parts[2] ?? '', 4, '0');
    }

    public function getUnitPriceText(Product $product, float $amount, bool $includesTax): Phrase
    {
        $store = $this->_storeManager->getStore();
        $format = function (bool $includingTax) use ($product, $amount, $includesTax, $store): string {
            $adjusted = $this->catalog->getTaxPrice(
                $product,
                $amount,
                $includingTax,
                store: $store,
                priceIncludesTax: $includesTax,
                roundPrice: false
            );
            return $this->currency->convertAndFormat($adjusted, false, PriceCurrencyInterface::DEFAULT_PRECISION, $store);
        };

        return match ($this->tax->getPriceDisplayType($store)) {
            TaxConfig::DISPLAY_TYPE_BOTH => __('%1 excl. tax / %2 incl. tax', $format(false), $format(true)),
            TaxConfig::DISPLAY_TYPE_INCLUDING_TAX => __('%1 incl. tax', $format(true)),
            default => __('%1 excl. tax', $format(false)),
        };
    }

    public function getExpiry(string $endsAt): DateTimeImmutable
    {
        return new DateTimeImmutable($endsAt, new DateTimeZone('UTC'));
    }
}
