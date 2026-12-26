<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Account;

use DOMDocument;
use DOMXPath;
use KramKit\CustomerSpecificPricing\Block\Account\Variants;
use Magento\Catalog\Model\Product;
use Magento\Framework\Escaper;
use Magento\Framework\Phrase;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\ZendEscaper;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class VariantsViewTest extends TestCase
{
    public function testShowsSearchBeforeAnyResultsAndOmitsOrderFormWhenEmpty(): void
    {
        $view = $this->view();
        $view->expects(self::never())->method('getFormKey');
        $initial = $this->xpath($this->render($view));
        self::assertSame(1, $initial->query('//form[@method="get" and @action="/kramkitpricing/account/variants"]')->length);
        self::assertSame(1, $initial->query('//input[@name="parent_sku"]/../following-sibling::div[1]/input[@name="variant_sku" and not(@required)]')->length);
        self::assertSame(0, $initial->query('//form[@method="post"] | //p[@class="kramkit-my-prices-empty"]')->length);

        $view->setBook(['items' => [], 'quantity' => '1', 'next_after' => null], 'EXAMPLE', 10);
        $empty = $this->xpath($this->render($view));
        $message = $empty->evaluate('normalize-space(//p[@class="kramkit-my-prices-empty"])');
        self::assertSame(
            'No variants with negotiated prices match this search. For large catalogs, narrow the search by entering the exact variant SKU.',
            $message
        );
        self::assertSame(0, $empty->query('//form[@method="post"]')->length);
        $startOver = $empty->query('//nav//a')->item(0)->getAttribute('href');
        parse_str((string)parse_url($startOver, PHP_URL_QUERY), $query);
        self::assertSame(['parent_sku' => 'EXAMPLE', 'qty' => '1', 'after' => '0'], $query);
    }

    public function testRendersTaxFormattedTierOnlyVariantAndPostsContiguousEscapedRows(): void
    {
        $view = $this->view();
        $parent = ' Café/"><script>test</script> ';
        $childSku = ' Blue &  "Small" ';
        $variantFilter = ' Café/"><script>variant</script> ';
        $options = [
            ['label' => ' Cólór  <script>test</script> ', 'value' => '  Blue & white '],
            ['label' => 'Size', 'value' => 'Wide'],
        ];
        $product = $this->createMock(Product::class);
        $product->expects(self::never())->method('getProductUrl');
        $view->expects(self::once())->method('getFormKey')->willReturn('test-key');
        $view->expects(self::exactly(2))->method('getUnitPriceText')->willReturnCallback(
            static function (Product $item, float $price, bool $includesTax) use ($product): Phrase {
                self::assertSame($product, $item);
                self::assertTrue($includesTax);
                return new Phrase('€%1 incl. tax', [number_format($price, 2, ',', '.')]);
            }
        );
        $view->setBook(['items' => [
            3 => ['name' => 'Café <script>test</script>', 'sku' => $childSku, 'product' => $product,
                'unit_price' => null, 'breaks' => [['quantity' => '10', 'unit_price' => 4.2]], 'variant_options' => $options],
            7 => ['name' => 'Green Extra Large', 'sku' => 'Green XL', 'product' => $product,
                'unit_price' => 5.5, 'ends_at' => null, 'breaks' => []],
        ], 'quantity' => '2.5', 'next_after' => 42, 'includes_tax' => true], $parent, 15);
        $view->setVariantSku($variantFilter);

        $html = $this->render($view);
        $xpath = $this->xpath($html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertSame($parent, $xpath->query('//input[@name="parent_sku"]')->item(0)->getAttribute('value'));
        self::assertSame($variantFilter, $xpath->query('//input[@name="variant_sku"]')->item(0)->getAttribute('value'));
        self::assertStringContainsString('Unit prices at quantity 2,5', $html);
        self::assertStringContainsString('Your price starts at a higher quantity.', $html);
        self::assertStringContainsString('From 10 units', $html);
        self::assertStringContainsString('€4,20 incl. tax', $html);
        self::assertStringContainsString('€5,50 incl. tax', $html);
        self::assertSame(0, $xpath->query('//li//a')->length);
        self::assertSame('SKU ' . $childSku, $xpath->query('(//li)[1]//p[@class="kramkit-variant-exact-text"]')->item(0)->textContent);
        $optionRows = $xpath->query('(//li)[1]//dl[@class="kramkit-variant-options"]/div');
        self::assertSame(2, $optionRows->length);
        foreach ($optionRows as $index => $row) {
            self::assertSame($options[$index]['label'], $xpath->evaluate('string(dt/bdi)', $row));
            self::assertSame($options[$index]['value'], $xpath->evaluate('string(dd/bdi)', $row));
        }
        self::assertSame(0, $xpath->query('(//li)[2]//dl[@class="kramkit-variant-options"]')->length);

        $form = '//form[@method="post" and @action="/kramkitpricing/account/review"]';
        self::assertSame(1, $xpath->query($form . '//button[normalize-space()="Review selected variants"]')->length);
        self::assertSame('test-key', $xpath->query($form . '/input[@name="form_key"]')->item(0)->getAttribute('value'));
        self::assertSame(6, $xpath->query($form . '//li//input')->length);
        foreach ([$childSku, 'Green XL'] as $index => $sku) {
            $row = $form . '//input[@name="rows[' . $index . ']';
            self::assertSame($sku, $xpath->query($row . '[sku]"]')->item(0)->getAttribute('value'));
            self::assertSame($parent, $xpath->query($row . '[parent_sku]"]')->item(0)->getAttribute('value'));
            self::assertSame('', $xpath->query($row . '[qty]"]')->item(0)->getAttribute('value'));
        }

        $next = $xpath->query('//nav//a[@rel="next"]')->item(0)->getAttribute('href');
        parse_str((string)parse_url($next, PHP_URL_QUERY), $query);
        self::assertSame(['parent_sku' => $parent, 'qty' => '2.5', 'after' => '42', 'variant_sku' => $variantFilter], $query);
        $startOver = $xpath->query('//nav//a[not(@rel)]')->item(0)->getAttribute('href');
        parse_str((string)parse_url($startOver, PHP_URL_QUERY), $query);
        self::assertSame(['parent_sku' => $parent, 'qty' => '2.5', 'after' => '0', 'variant_sku' => $variantFilter], $query);
        self::assertSame('/kramkitpricing/account/index', $xpath->query('//a')->item(0)->getAttribute('href'));
    }

    public function testLayoutKeepsResultsPrivateAndUsesHistoryGuard(): void
    {
        $layout = new DOMDocument();
        self::assertTrue($layout->load(dirname(__DIR__, 3) . '/view/frontend/layout/kramkitpricing_account_variants.xml'));
        $xpath = new DOMXPath($layout);
        self::assertSame(1, $xpath->query('/page/update[@handle="customer_account"]')->length);
        self::assertSame(1, $xpath->query('//block[@name="kramkit.customer.variants" and @cacheable="false"]')->length);
        self::assertSame(1, $xpath->query('/page/head/script[@src="KramKit_CustomerSpecificPricing::js/price-book.js"]')->length);
    }

    private function view(): Variants
    {
        $view = $this->getMockBuilder(Variants::class)->disableOriginalConstructor()
            ->onlyMethods(['getFormKey', 'getUrl', 'formatQuantity', 'getUnitPriceText'])->getMock();
        $view->method('getUrl')->willReturnCallback(static function (string $path, array $params): string {
            self::assertTrue($params['_nosid']);
            return '/' . $path . (isset($params['_query']) ? '?' . http_build_query($params['_query']) : '');
        });
        $view->method('formatQuantity')->willReturnCallback(static fn (string $qty): string => str_replace('.', ',', $qty));
        return $view;
    }

    private function render(Variants $block): string
    {
        $escaper = new Escaper();
        $inline = $this->createStub(InlineInterface::class);
        $inline->method('isAllowed')->willReturn(false);
        (new ReflectionProperty($escaper, 'translateInline'))->setValue($escaper, $inline);
        (new ReflectionProperty($escaper, 'escaper'))->setValue($escaper, new ZendEscaper());

        ob_start();
        try {
            include dirname(__DIR__, 3) . '/view/frontend/templates/account/variants.phtml';
            return (string)ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        self::assertTrue($document->loadHTML('<!doctype html><meta charset="utf-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING));
        return new DOMXPath($document);
    }
}
