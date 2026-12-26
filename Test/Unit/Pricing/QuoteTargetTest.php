<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Pricing;

use KramKit\CustomerSpecificPricing\Model\Pricing\Eligibility;
use KramKit\CustomerSpecificPricing\Model\Pricing\QuoteTarget;
use Magento\Catalog\Model\Product;
use Magento\Quote\Model\Quote\Item;
use Magento\Quote\Model\Quote\Item\Option;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QuoteTargetTest extends TestCase
{
    private QuoteTarget $target;

    protected function setUp(): void
    {
        $this->target = new QuoteTarget(new Eligibility());
    }

    public function testOnlyAConsistentSingleSelectionPricesTheConfigurableLine(): void
    {
        $parent = $this->line(10, 'configurable');
        $variant = $this->line(11);
        $parent->addChild($variant);
        self::assertNull($this->target->product($parent));
        $selection = $this->option('simple_product', '12');
        $parent->addOption($selection);
        self::assertNull($this->target->product($parent));
        $selection->setValue('11');
        self::assertSame($variant->getProduct(), $this->target->product($parent));
        $parent->addChild($this->line(12));
        self::assertNull($this->target->product($parent));
    }

    public function testSelectedOptionsOrAnExistingChildOverridePreventAdjustment(): void
    {
        $parent = $this->line(10, 'configurable');
        $variant = $this->line(11);
        $parent->addChild($variant)->addOption($this->option('simple_product', '11'));
        $variant->setData('original_custom_price', 0);
        self::assertNull($this->target->product($parent));
        $variant->unsetData('original_custom_price');
        $parent->addOption($this->option('option_ids', '99'));
        self::assertNull($this->target->product($parent));
    }

    #[DataProvider('types')]
    public function testStandaloneEligibility(string $type, bool $eligible): void
    {
        $item = $this->line(10, $type);
        self::assertSame($eligible ? $item->getProduct() : null, $this->target->product($item));
        $item->setData('custom_price', 1);
        self::assertNull($this->target->product($item));
        $item->unsetData('custom_price')->isDeleted(true);
        self::assertNull($this->target->product($item));
    }

    public static function types(): array
    {
        return [['simple', true], ['virtual', true], ['bundle', false], ['configurable', false]];
    }

    private function line(int $id, string $type = 'simple'): Item
    {
        $product = (new \ReflectionClass(Product::class))->newInstanceWithoutConstructor();
        $product->setData(['entity_id' => $id, 'type_id' => $type]);
        $item = (new \ReflectionClass(Item::class))->newInstanceWithoutConstructor();
        return $item->setData(['product_id' => $id, 'product' => $product, 'qty' => 1]);
    }

    private function option(string $code, string $value): Option
    {
        $option = (new \ReflectionClass(Option::class))->newInstanceWithoutConstructor();
        return $option->setData(['code' => $code, 'value' => $value]);
    }
}
