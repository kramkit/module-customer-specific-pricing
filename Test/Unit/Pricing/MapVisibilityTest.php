<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Pricing;

use KramKit\CustomerSpecificPricing\Model\Config;
use KramKit\CustomerSpecificPricing\Model\Pricing\AgreementLookup;
use KramKit\CustomerSpecificPricing\Model\Pricing\Calculator;
use KramKit\CustomerSpecificPricing\Model\Pricing\CatalogOffers;
use KramKit\CustomerSpecificPricing\Model\Pricing\Eligibility;
use KramKit\CustomerSpecificPricing\Model\Pricing\Visibility;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Msrp\Helper\Data as Msrp;
use Magento\Msrp\Pricing\MsrpPriceCalculatorInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MapVisibilityTest extends TestCase
{
    #[DataProvider('thresholds')]
    public function testVisibilityRequiresAnApplicableMinimumPrice(bool $enabled, float $threshold, bool $protected): void
    {
        $product = $this->createStub(Product::class);
        $msrp = $this->createStub(Msrp::class);
        $msrp->method('canApplyMsrp')->willReturn($enabled);
        $prices = $this->createMock(MsrpPriceCalculatorInterface::class);
        $prices->expects($enabled ? self::once() : self::never())->method('getMsrpPriceValue')
            ->with($product)->willReturn($threshold);
        $offers = new CatalogOffers(
            $this->createStub(Config::class),
            $this->createStub(AgreementLookup::class),
            new Eligibility(),
            $this->createStub(Visibility::class),
            $this->createStub(CollectionFactory::class),
            $msrp,
            $prices,
            new Calculator()
        );
        self::assertSame($protected, $offers->isMapProtected($product));
    }

    public static function thresholds(): array
    {
        return [[true, 0.0, false], [false, 40.0, false], [true, 40.0, true]];
    }
}
