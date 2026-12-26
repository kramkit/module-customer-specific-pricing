<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Account;

use DOMDocument;
use DOMElement;
use DOMXPath;
use KramKit\CustomerSpecificPricing\Block\Account\MyPrices;
use KramKit\CustomerSpecificPricing\Block\Account\NavigationLink;
use KramKit\CustomerSpecificPricing\Model\Config;
use Magento\Catalog\Helper\Data as CatalogHelper;
use Magento\Catalog\Model\Product;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DefaultPathInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Escaper;
use Magento\Framework\Locale\ResolverInterface;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\Url\Encoder;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\Template;
use Magento\Framework\ZendEscaper;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Tax\Model\Config as TaxConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

final class MyPricesViewTest extends TestCase
{
    public function testRendersNativeFormsAndExactLinksWithoutAgreementData(): void
    {
        $sku = ' Café/A+B ';
        $malicious = '"><script>alert(1)</script>';
        $productUrl = '/cafe.html?query=" onmouseover="alert(1)';
        $view = $this->view();
        $view->setBook([
            'items' => [
                [
                    'product' => $this->product(18, $productUrl), 'sku' => $sku, 'name' => 'Café ' . $malicious,
                    'quantity' => '2.125', 'unit_price' => 12.5, 'ends_at' => '2027-02-01 15:30:00',
                    'breaks' => [['quantity' => '5.25', 'unit_price' => 10.0]],
                    'reference' => 'confidential reference', 'agreement_id' => 'secret-agreement-id',
                ],
                [
                    'product' => $this->product(27, '/only-higher.html'), 'sku' => 'ONLY-HIGHER', 'name' => 'Higher tier',
                    'quantity' => '2.125', 'unit_price' => null, 'ends_at' => null,
                    'breaks' => [['quantity' => '10', 'unit_price' => 5.0]],
                ],
            ],
            'quantity' => '2.125', 'next_after' => 27, 'currency' => 'USD', 'includes_tax' => true,
        ], $sku, 7);

        $html = $this->render($view);
        $xpath = $this->xpath($html);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertStringNotContainsString('confidential reference', $html);
        self::assertStringNotContainsString('secret-agreement-id', $html);
        self::assertSame(0, $xpath->query('//*[@onmouseover]')->length);
        self::assertSame(0, $xpath->query('//script')->length);
        self::assertSame(1, $xpath->query('//form[@method="get"]')->length);
        self::assertSame(0, $xpath->query('//form[@action="/kramkitpricing/account/review"]')->length);
        self::assertSame(0, $xpath->query('//a[@href="/kramkitpricing/account/variants"]')->length);
        self::assertSame(0, $xpath->query('//input[@form="kramkit-quick-order-rows"]')->length);
        self::assertSame($sku, $this->inputValue($xpath, '//form[@method="get"]', 'sku'));
        self::assertSame($productUrl, $xpath->query('//h3/a')->item(0)->getAttribute('href'));
        self::assertSame('2027-02-01T15:30:00+00:00', $xpath->query('//time')->item(0)->getAttribute('datetime'));
        self::assertStringContainsString('10,00 € excl. tax / 12,50 € incl. tax', $html);
        self::assertStringContainsString('8,00 € excl. tax / 10,00 € incl. tax', $html);
        self::assertStringContainsString('CSV prices use USD incl. tax.', $html);
        self::assertStringContainsString('Your price starts at a higher quantity.', $html);

        $cart = '//form[@method="post" and @action="/checkout/cart/add"]';
        self::assertSame(1, $xpath->query($cart)->length);
        self::assertSame('session-form-key', $this->inputValue($xpath, $cart, 'form_key'));
        self::assertSame('18', $this->inputValue($xpath, $cart, 'product'));
        self::assertSame('2,125', $this->inputValue($xpath, $cart, 'qty'));
        self::assertSame(0, $xpath->query($cart . '/input[@name="custom_price" or @name="price"]')->length);
        self::assertSame((new Encoder())->encode($this->link($sku, '2.125', 7)), $this->inputValue($xpath, $cart, 'uenc'));

        $export = '//form[@method="post" and @action="/kramkitpricing/account/export"]';
        self::assertSame('session-form-key', $this->inputValue($xpath, $export, 'form_key'));
        self::assertSame($sku, $this->inputValue($xpath, $export, 'sku'));
        self::assertSame('2.125', $this->inputValue($xpath, $export, 'qty'));
        self::assertSame('7', $this->inputValue($xpath, $export, 'after'));
        self::assertSame(1, $xpath->query($export . '//input[@name="scope" and @type="checkbox" and @value="all" and not(@checked)]')->length);

        $breaks = $xpath->query('//dt/a');
        self::assertSame(2, $breaks->length);
        self::assertSame($this->link($sku, '5.25'), $breaks->item(0)->getAttribute('href'));
        self::assertSame('From 5,25 units', trim($breaks->item(0)->textContent));
        self::assertSame($this->link('ONLY-HIGHER', '10'), $breaks->item(1)->getAttribute('href'));
        self::assertSame($this->link($sku, '2.125', 27), $xpath->query('//nav/a[@rel="next"]')->item(0)->getAttribute('href'));
        self::assertSame($this->link($sku, '2.125', 0), $xpath->query('//nav/a[normalize-space()="Start over"]')->item(0)->getAttribute('href'));
    }

    public function testQuickOrderAcceptsSheetsAndIndependentOptionalQuantities(): void
    {
        $view = $this->view(true);
        $view->setBook([
            'items' => [
                [
                    'product' => $this->product(18, '/first.html'), 'sku' => ' café,"A" ', 'name' => 'First',
                    'quantity' => '1', 'unit_price' => 12.5, 'ends_at' => null, 'breaks' => [],
                ],
                [
                    'product' => $this->product(27, '/second.html'), 'sku' => 'SECOND', 'name' => 'Second',
                    'quantity' => '1', 'unit_price' => null, 'ends_at' => null, 'breaks' => [],
                ],
            ],
            'quantity' => '1', 'next_after' => null, 'currency' => 'USD', 'includes_tax' => true,
        ], '', 0);

        $html = $this->render($view);
        $xpath = $this->xpath($html);
        $review = '//form[@method="post" and @action="/kramkitpricing/account/review"]';
        self::assertSame(2, $xpath->query($review)->length);
        self::assertSame(0, $xpath->query('//form//form')->length);
        $sheet = '//details' . $review . '[@enctype="multipart/form-data"]';
        self::assertSame('session-form-key', $this->inputValue($xpath, $sheet, 'form_key'));
        self::assertSame(1, $xpath->query($sheet . '//textarea[@name="sheet"]')->length);
        self::assertSame(1, $xpath->query($sheet . '//input[@type="file" and @name="upload" and @accept=".csv,.tsv"]')->length);
        self::assertStringContainsString('The header sku,qty is optional. Limit 50 SKUs and 32 KiB.', $html);
        self::assertStringContainsString('For configurable variants, use the header sku,qty,parent_sku.', $html);

        $rows = $review . '[@id="kramkit-quick-order-rows"]';
        self::assertSame('session-form-key', $this->inputValue($xpath, $rows, 'form_key'));
        self::assertSame(1, $xpath->query($rows . '/button[@type="submit"]')->length);
        $rowSkus = $xpath->query('//input[@form="kramkit-quick-order-rows" and @type="hidden"]');
        self::assertSame(2, $rowSkus->length);
        self::assertSame('rows[0][sku]', $rowSkus->item(0)->getAttribute('name'));
        self::assertSame(' café,"A" ', $rowSkus->item(0)->getAttribute('value'));
        self::assertSame('rows[1][sku]', $rowSkus->item(1)->getAttribute('name'));
        self::assertSame('SECOND', $rowSkus->item(1)->getAttribute('value'));
        $rowQuantities = $xpath->query('//input[@form="kramkit-quick-order-rows" and @type="number" and @step="0.0001" and not(@required) and not(@value)]');
        self::assertSame(2, $rowQuantities->length);
        self::assertSame('rows[0][qty]', $rowQuantities->item(0)->getAttribute('name'));
        self::assertSame('rows[1][qty]', $rowQuantities->item(1)->getAttribute('name'));
        self::assertSame(1, $xpath->query('//label[@for="kramkit-quick-order-qty-0"]')->length);
        self::assertSame(1, $xpath->query('//form[@method="post" and @action="/checkout/cart/add"]')->length);
        self::assertSame(1, $xpath->query('//form[@method="post" and @action="/kramkitpricing/account/export"]')->length);
    }

    public function testQuickOrderSheetIsAvailableWithoutDisplayedPrices(): void
    {
        $xpath = $this->xpath($this->render($this->view(true)));
        self::assertSame(1, $xpath->query('//details/form[@action="/kramkitpricing/account/review"]')->length);
        self::assertSame(0, $xpath->query('//form[@id="kramkit-quick-order-rows"]')->length);
        self::assertSame(0, $xpath->query('//details[@open]')->length);
        self::assertSame(
            1,
            $xpath->query('//a[@href="/kramkitpricing/account/variants" and not(ancestor::details) and normalize-space()="Find variants by parent SKU"]')->length
        );
    }

    public function testRecoveredSheetIsEscapedAndReadyForManualReview(): void
    {
        $view = $this->view(true);
        $sheet = "sku,qty,parent_sku\n\"CHILD\",\"2.25\",\"bad</textarea><script>alert(1)</script>\"\n";
        $view->setRetrySheet($sheet);

        $html = $this->render($view);
        $xpath = $this->xpath($html);
        $textarea = $xpath->query('//details[@open]/form[@method="post"]//textarea[@name="sheet"]')->item(0);
        self::assertSame($sheet, $textarea->textContent);
        self::assertSame('kramkit-quick-order-help kramkit-quick-order-retry-note', $textarea->getAttribute('aria-describedby'));
        self::assertStringContainsString('Check the quantities from your previous quick order, then review the sheet again.', $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertSame(0, $xpath->query('//form[@action="/kramkitpricing/account/confirm"]')->length);
    }

    #[DataProvider('exportPages')]
    public function testExportAllIsOfferedOnlyWithEvidenceOfMultiplePages(int $after, ?int $next, int $options): void
    {
        $view = $this->view();
        $view->setBook([
            'items' => [[
                'product' => $this->product(18, '/example.html'), 'sku' => 'EXAMPLE', 'name' => 'Example',
                'quantity' => '1', 'unit_price' => 12.5, 'ends_at' => null, 'breaks' => [],
            ]],
            'quantity' => '1', 'next_after' => $next, 'currency' => 'USD', 'includes_tax' => true,
        ], '', $after);
        $xpath = $this->xpath($this->render($view));
        $export = '//form[@method="post" and @action="/kramkitpricing/account/export"]';
        self::assertSame(1, $xpath->query($export . '//button[@type="submit" and normalize-space()="Download CSV"]')->length);
        self::assertSame($options, $xpath->query($export . '//input[@name="scope" and @value="all"]')->length);
    }

    public static function exportPages(): iterable
    {
        yield 'only page' => [0, null, 0];
        yield 'first of multiple pages' => [0, 18, 1];
        yield 'last of multiple pages' => [5, null, 1];
    }

    #[DataProvider('emptyStates')]
    public function testEmptyAndInvalidQueriesOfferNoPrivatePostActions(bool $invalid, string $message): void
    {
        $view = $this->view();
        if ($invalid) {
            $view->setQueryError();
        }

        $html = $this->render($view);
        self::assertStringContainsString($message, $html);
        self::assertSame(0, $this->xpath($html)->query('//form[@method="post"]')->length);
        self::assertSame(0, $this->xpath($html)->query('//input[@name="form_key"]')->length);
    }

    public static function emptyStates(): iterable
    {
        yield 'no matches' => [false, 'No prices match your current filters.'];
        yield 'invalid input' => [true, 'Enter an exact SKU or adjust the quantity'];
    }

    #[DataProvider('stores')]
    public function testNavigationUsesTheCurrentStoreSetting(bool $enabled): void
    {
        $config = $this->createMock(Config::class);
        $config->expects(self::once())->method('isPriceBookEnabled')->with(3)->willReturn($enabled);
        $link = new NavigationLink($this->context(), $this->createStub(DefaultPathInterface::class), $config, [
            'label' => 'My Prices', 'path' => 'kramkitpricing/account/index', 'current' => true,
        ]);
        $html = (new ReflectionMethod(NavigationLink::class, '_toHtml'))->invoke($link);

        if ($enabled) {
            self::assertStringContainsString('<strong>My Prices</strong>', $html);
        } else {
            self::assertSame('', $html);
        }
    }

    public static function stores(): iterable
    {
        yield 'enabled' => [true];
        yield 'disabled' => [false];
    }

    public function testPrivatePriceContentDisablesFullPageCaching(): void
    {
        $layout = new DOMDocument();
        self::assertTrue($layout->load(dirname(__DIR__, 3) . '/view/frontend/layout/kramkitpricing_account_index.xml'));
        $xpath = new DOMXPath($layout);
        self::assertSame(1, $xpath->query('/page/update[@handle="customer_account"]')->length);
        self::assertSame(1, $xpath->query('//block[@name="kramkit.customer.my.prices" and @cacheable="false"]')->length);
    }

    private function view(bool $quickOrder = false): MyPrices
    {
        $currency = $this->createStub(PriceCurrencyInterface::class);
        $currency->method('convertAndFormat')->willReturnCallback(
            static fn (float $amount) => number_format($amount, 2, ',', '.') . ' €'
        );
        $tax = $this->createStub(TaxConfig::class);
        $tax->method('getPriceDisplayType')->willReturn(TaxConfig::DISPLAY_TYPE_BOTH);
        $catalog = $this->createStub(CatalogHelper::class);
        $catalog->method('getTaxPrice')->willReturnCallback(static function (
            Product $product,
            float $amount,
            bool $includingTax,
            $shipping,
            $billing,
            $class,
            Store $store,
            bool $priceIncludesTax,
            bool $roundPrice
        ): float {
            self::assertSame(3, $store->getId());
            self::assertTrue($priceIncludesTax);
            self::assertFalse($roundPrice);
            return $includingTax ? $amount : $amount / 1.25;
        });
        $locale = $this->createStub(ResolverInterface::class);
        $locale->method('getLocale')->willReturn('de_DE');
        $formKey = $this->createStub(FormKey::class);
        $formKey->method('getFormKey')->willReturn('session-form-key');
        return new MyPrices($this->context($quickOrder), $catalog, $currency, $tax, $locale, $formKey, new Encoder());
    }

    private function context(bool $quickOrder = false): Template\Context
    {
        $context = $this->createStub(Template\Context::class);
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturnCallback(static function (string $path, string $scope, int $store) use ($quickOrder): bool {
            self::assertSame('kramkit_customer_pricing/general/quick_order', $path);
            self::assertSame(ScopeInterface::SCOPE_STORE, $scope);
            self::assertSame(3, $store);
            return $quickOrder;
        });
        $context->method('getScopeConfig')->willReturn($config);
        $stores = $this->createStub(StoreManagerInterface::class);
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(3);
        $stores->method('getStore')->willReturn($store);
        $context->method('getStoreManager')->willReturn($stores);
        $urls = $this->createStub(UrlInterface::class);
        $urls->method('getUrl')->willReturnCallback(static function (string $path, array $params = []): string {
            return '/' . $path . (isset($params['_query']) ? '?' . http_build_query($params['_query'], '', '&', PHP_QUERY_RFC3986) : '');
        });
        $context->method('getUrlBuilder')->willReturn($urls);
        $timezone = $this->createStub(TimezoneInterface::class);
        $timezone->method('formatDateTime')->willReturn('01.02.2027, 16:30:00');
        $context->method('getLocaleDate')->willReturn($timezone);
        $context->method('getEscaper')->willReturn($this->escaper());
        return $context;
    }

    private function escaper(): Escaper
    {
        $escaper = new Escaper();
        $inline = $this->createStub(InlineInterface::class);
        $inline->method('isAllowed')->willReturn(false);
        (new ReflectionProperty($escaper, 'translateInline'))->setValue($escaper, $inline);
        (new ReflectionProperty($escaper, 'escaper'))->setValue($escaper, new ZendEscaper());
        return $escaper;
    }

    private function product(int $id, string $url): Product
    {
        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn($id);
        $product->method('getProductUrl')->willReturn($url);
        return $product;
    }

    private function render(MyPrices $block): string
    {
        $escaper = $this->escaper();
        ob_start();
        try {
            include dirname(__DIR__, 3) . '/view/frontend/templates/account/my-prices.phtml';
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

    private function inputValue(DOMXPath $xpath, string $form, string $name): string
    {
        $input = $xpath->query($form . '//input[@name="' . $name . '"]')->item(0);
        self::assertInstanceOf(DOMElement::class, $input);
        return $input->getAttribute('value');
    }

    private function link(string $sku, string $quantity, ?int $after = null): string
    {
        $query = ['sku' => $sku, 'qty' => $quantity];
        if ($after !== null) {
            $query['after'] = $after;
        }
        return '/kramkitpricing/account/index?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}
