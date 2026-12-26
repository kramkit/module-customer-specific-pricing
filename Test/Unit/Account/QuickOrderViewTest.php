<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Account;

use DOMDocument;
use DOMXPath;
use KramKit\CustomerSpecificPricing\Block\Account\MyPrices;
use Magento\Framework\Escaper;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\ZendEscaper;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class QuickOrderViewTest extends TestCase
{
    public function testReviewRendersExactBaseAmountsAndPostsOnlyConfirmationToken(): void
    {
        $view = $this->view();
        $sheet = "sku,qty\n\"café, A\",1.2500";
        $token = 'review-key"><script>alert(1)</script>';
        $view->setReview([
            'items' => [[
                'line' => 2, 'sku' => 'café, A', 'qty' => '1.2500', 'existing' => '2', 'quantity' => '3.25',
                'name' => 'Café <script>alert(1)</script>', 'unit_price' => '0.2',
                'total' => '1234567890123456.0001', 'error' => '',
            ]],
            'currency' => 'USD', 'includes_tax' => true, 'total' => '1234567890123456.0001',
        ], $sheet, $token, '');

        $html = $this->render($view);
        $xpath = $this->xpath($html);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringContainsString('Line 2 (café, A)', $html);
        self::assertStringContainsString('Café &lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringContainsString('Reviewed prices include catalog tax and use the website base currency (USD).', $html);
        self::assertStringContainsString('Final taxes, discounts, and cart rules are applied in the cart.', $html);
        foreach ([
            'Already in cart' => '2',
            'Quantity to add' => '1.2500',
            'Resulting quantity' => '3.25',
            'Unit price' => 'USD 0.2000',
            'Resulting line total' => 'USD 1234567890123456.0001',
        ] as $label => $value) {
            $term = $xpath->query(sprintf('//div[dt[normalize-space()="%s"]]/dd', $label));
            self::assertSame($value, trim($term->item(0)->textContent));
        }
        self::assertSame('1234567890123456.0001', $xpath->query('//p/strong')->item(0)->textContent);

        $confirm = '//form[@method="post" and @action="/kramkitpricing/account/confirm"]';
        self::assertSame(1, $xpath->query($confirm . '/button[normalize-space()="Add all to cart"]')->length);
        self::assertSame(2, $xpath->query($confirm . '/input')->length);
        self::assertSame('form-key', $xpath->query($confirm . '/input[@name="form_key"]')->item(0)->getAttribute('value'));
        self::assertSame($token, $xpath->query($confirm . '/input[@type="hidden" and @name="token"]')->item(0)->getAttribute('value'));
        self::assertSame($sheet, $xpath->query('//details[not(@open)]//textarea[@name="sheet"]')->item(0)->textContent);
        self::assertSame(0, $xpath->query('//dt[normalize-space()="Parent SKU"]')->length);
        self::assertSame('/kramkitpricing/account/index', $xpath->query('//a')->item(0)->getAttribute('href'));
    }

    public function testSavingsChoiceSubmitsOnlyAnEditableSheetForAnotherReview(): void
    {
        $view = $this->view();
        $parentSku = ' Parent, </textarea><script>test</script> ';
        $parentName = 'Parent <em>description</em>';
        $sheet = "sku,qty,parent_sku\n\"SKU\",\"9\",\"$parentSku\"";
        $offered = "sku,qty,parent_sku\n\"SKU\",\"10\",\"$parentSku\"";
        $view->setReview([
            'items' => [[
                'line' => 1, 'sku' => 'SKU', 'qty' => '9', 'existing' => '0', 'quantity' => '9', 'name' => 'Sample',
                'unit_price' => '19.0000', 'total' => '171.0000', 'error' => '',
                'suggestion' => ['quantity' => '10', 'unit_price' => '15.0000', 'saving' => '21.0000'],
                'parent_sku' => $parentSku, 'parent_name' => $parentName,
            ]],
            'currency' => 'EUR', 'includes_tax' => false, 'total' => '171.0000',
            'alternative' => ['sheet' => $offered, 'total' => '150.0000', 'saving' => '21.0000'],
        ], $sheet, 'private-token', '');
        $html = $this->render($view);
        $xpath = $this->xpath($html);
        self::assertStringContainsString('EUR 21.0000 less', $html);
        self::assertStringNotContainsString('<script>', $html);
        $path = '//form[button[normalize-space()="Review suggested quantities"]]';
        self::assertSame('/kramkitpricing/account/review', $xpath->query($path)->item(0)->getAttribute('action'));
        self::assertSame(0, $xpath->query($path . '/input[@name="token"]')->length);
        self::assertSame($offered, $xpath->query($path . '/textarea[@name="sheet"]')->item(0)->textContent);
        self::assertSame($sheet, $xpath->query('//details//textarea')->item(0)->textContent);
        self::assertSame($parentSku, $xpath->query('//div[dt[normalize-space()="Parent SKU"]]/dd')->item(0)->textContent);
        self::assertSame($parentName, $xpath->query('//div[dt[normalize-space()="Configurable product"]]/dd')->item(0)->textContent);
    }

    public function testVariantOptionsPreserveExactLabelsAndValuesInReview(): void
    {
        $view = $this->view();
        $parent = ' Café  A ';
        $sku = ' Green  XL ';
        $options = [
            ['label' => ' Cólór <script>test</script> ', 'value' => '  Green & gold  '],
            ['label' => 'Size', 'value' => ' Extra  Wide '],
        ];
        $view->setReview([
            'items' => [[
                'line' => 1, 'sku' => $sku, 'qty' => '2', 'existing' => '0', 'quantity' => '2',
                'name' => 'Green Extra Wide', 'parent_sku' => $parent, 'parent_name' => 'Café A',
                'unit_price' => '12.5', 'total' => '25', 'error' => '', 'variant_options' => $options,
            ]],
            'currency' => 'EUR', 'includes_tax' => false, 'total' => '25',
        ], 'test-sheet', 'test-token', '');

        $html = $this->render($view);
        $xpath = $this->xpath($html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertSame("Line 1 ($sku)", $xpath->evaluate('string(//li/h2/span[@class="kramkit-variant-exact-text"])'));
        self::assertSame($parent, $xpath->evaluate('string(//div[dt[normalize-space()="Parent SKU"]]/dd/bdi)'));
        $rows = $xpath->query('//li//dl/div[@class="kramkit-variant-option"]');
        self::assertSame(2, $rows->length);
        foreach ($rows as $index => $row) {
            self::assertSame($options[$index]['label'], $xpath->evaluate('string(dt/bdi)', $row));
            self::assertSame($options[$index]['value'], $xpath->evaluate('string(dd/bdi)', $row));
        }
    }

    public function testInvalidReviewShowsLineIssuesAndEditableInputWithoutConfirmation(): void
    {
        $view = $this->view();
        $sheet = "sku,qty,parent_sku\nBAD,1,bad</textarea><script>alert(1)</script>";
        $view->setReview([
            'items' => [[
                'line' => 7, 'sku' => 'BAD', 'qty' => '1', 'existing' => '0', 'quantity' => '1', 'name' => '',
                'unit_price' => null, 'total' => null, 'error' => 'Check & correct <this> SKU.',
                'parent_sku' => 'bad</textarea><script>alert(1)</script>', 'parent_name' => 'Internal name',
            ]],
            'currency' => 'EUR', 'includes_tax' => false, 'total' => null,
        ], $sheet, '', 'Fix <these> lines.');

        $html = $this->render($view);
        $xpath = $this->xpath($html);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringContainsString('Reviewed prices exclude catalog tax and use the website base currency (EUR).', $html);
        self::assertStringContainsString('Line 7 (BAD)', $html);
        self::assertStringContainsString('Check &amp; correct &lt;this&gt; SKU.', $html);
        self::assertStringContainsString('Edit the order sheet and review it again before adding items to your cart.', $html);
        self::assertStringContainsString('For configurable variants, use the header sku,qty,parent_sku.', $html);
        self::assertStringNotContainsString('Internal name', $html);
        self::assertSame(
            'bad</textarea><script>alert(1)</script>',
            $xpath->query('//div[dt[normalize-space()="Parent SKU"]]/dd')->item(0)->textContent
        );
        self::assertSame('Fix <these> lines.', trim($xpath->query('//*[@role="alert"]')->item(0)->textContent));
        self::assertSame($sheet, $xpath->query('//details[@open]//textarea[@name="sheet"]')->item(0)->textContent);
        self::assertSame(1, $xpath->query('//form[@method="post" and @action="/kramkitpricing/account/review"]/input[@name="form_key"]')->length);
        self::assertSame(0, $xpath->query('//form[@action="/kramkitpricing/account/confirm"]')->length);
        self::assertSame(0, $xpath->query('//input[@name="token"]')->length);
        self::assertSame(1, $xpath->query('//dt[normalize-space()="Quantity to add"]')->length);
        self::assertSame(0, $xpath->query('//dt[normalize-space()="Already in cart" or normalize-space()="Resulting quantity" or normalize-space()="Unit price"]')->length);
    }

    public function testInputErrorsKeepAnOpenRetryWithoutAReview(): void
    {
        $view = $this->view();
        $view->setReview([], 'INVALID', '', 'Choose an order sheet.');
        $xpath = $this->xpath($this->render($view));

        self::assertSame(0, $xpath->query('//li')->length);
        self::assertSame(1, $xpath->query('//form')->length);
        self::assertSame('INVALID', $xpath->query('//details[@open]//textarea')->item(0)->textContent);
    }

    public function testReviewLayoutUsesPrivateAccountContentAndHistoryGuard(): void
    {
        $layout = new DOMDocument();
        self::assertTrue($layout->load(dirname(__DIR__, 3) . '/view/frontend/layout/kramkitpricing_account_review.xml'));
        $xpath = new DOMXPath($layout);
        self::assertSame(1, $xpath->query('/page/update[@handle="customer_account"]')->length);
        self::assertSame(1, $xpath->query('//block[@name="kramkit.customer.quick.order" and @cacheable="false"]')->length);
        self::assertSame(1, $xpath->query('/page/head/script[@src="KramKit_CustomerSpecificPricing::js/price-book.js"]')->length);
    }

    private function view(): MyPrices
    {
        $view = $this->getMockBuilder(MyPrices::class)->disableOriginalConstructor()
            ->onlyMethods(['getFormKey', 'getUrl'])->getMock();
        $view->expects(self::once())->method('getFormKey')->willReturn('form-key');
        $view->method('getUrl')->willReturnCallback(static function (string $path, array $params): string {
            self::assertSame(['_nosid' => true], $params);
            return '/' . $path;
        });
        return $view;
    }

    private function render(MyPrices $block): string
    {
        $escaper = new Escaper();
        $inline = $this->createStub(InlineInterface::class);
        $inline->method('isAllowed')->willReturn(false);
        (new ReflectionProperty($escaper, 'translateInline'))->setValue($escaper, $inline);
        (new ReflectionProperty($escaper, 'escaper'))->setValue($escaper, new ZendEscaper());

        ob_start();
        try {
            include dirname(__DIR__, 3) . '/view/frontend/templates/account/quick-order.phtml';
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
