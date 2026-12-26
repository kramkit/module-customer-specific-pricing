<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Block\Account;

class Variants extends MyPrices
{
    private const PATH = 'kramkitpricing/account/variants';

    private string $variantSku = '';

    public function setVariantSku(string $sku): void
    {
        $this->variantSku = $sku;
    }

    public function getVariantSku(): string
    {
        return $this->variantSku;
    }

    public function getSearchUrl(): string
    {
        return $this->getUrl(self::PATH, ['_nosid' => true]);
    }

    public function getPageUrl(int $after): string
    {
        $query = [
            'parent_sku' => $this->getSku(),
            'qty' => $this->getBook()['quantity'] ?? '1',
            'after' => $after,
        ];
        if ($this->variantSku !== '') {
            $query['variant_sku'] = $this->variantSku;
        }
        return $this->getUrl(self::PATH, ['_nosid' => true, '_query' => $query]);
    }
}
