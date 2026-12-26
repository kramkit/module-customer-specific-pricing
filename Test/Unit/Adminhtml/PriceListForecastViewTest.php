<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Adminhtml;

use KramKit\CustomerSpecificPricing\Block\Adminhtml\PriceList;
use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Pricelist\Forecast;
use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Pricelist\Index;
use KramKit\CustomerSpecificPricing\Model\PriceList\Manager;
use Magento\Backend\Block\Template;
use Magento\Framework\App\Request\Http;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Escaper;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\ZendEscaper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PriceListForecastViewTest extends TestCase
{
    private const PRICING_PERMISSIONS = [Index::ADMIN_RESOURCE, Forecast::ADMIN_RESOURCE];
    private const ORDER_VIEW = 'Magento_Sales::sales_order';
    private const UNTRUSTED_SKU = 'Éxact &lt;SKU&gt;</textarea><script>alert(1)</script>';
    private const SAMPLE = "customer_id,sku,qty,occurrences\n19," . self::UNTRUSTED_SKU . ",2.0001,2";

    public function testSamplePreviewEscapesExactInputAndDisplaysExactWeightedAmounts(): void
    {
        $screen = $this->screen(self::PRICING_PERMISSIONS);
        $screen->setForecast(18, 'current', [
            'store_id' => 4, 'mode' => 'sample', 'days' => 30, 'csv' => self::SAMPLE,
        ], $this->forecastResult('sample'));

        self::assertSame('review', $screen->getScreen());
        self::assertSame(18, $screen->getDetail()['list_id']);
        $html = $this->render($screen);
        $xpath = $this->parse($html);
        $sampleForm = '//form[contains(@action, "/pricelist/forecast")][input[@name="mode" and @value="sample"]]';
        self::assertSame('post', $xpath->evaluate('string(' . $sampleForm . '/@method)'));
        self::assertSame('form-key', $xpath->evaluate('string(' . $sampleForm . '/input[@name="form_key"]/@value)'));
        self::assertSame('4', $xpath->evaluate('string(' . $sampleForm . '//option[@selected]/@value)'));
        self::assertSame(self::SAMPLE, $xpath->evaluate('string(' . $sampleForm . '//textarea[@name="csv"])'));
        self::assertSame(0.0, $xpath->evaluate('count(' . $sampleForm . '//*[@name="days"])'));
        self::assertSame(1.0, $xpath->evaluate('count(//form[contains(@action, "/pricelist/simulate")])'));
        self::assertSame(self::UNTRUSTED_SKU, $xpath->evaluate('string(//div[@aria-labelledby="price-list-demand-result-heading"]//tbody//code)'));
        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('Recent orders', $html);
        self::assertStringContainsString('CAD 9007199254740997.00000000', $html);
        self::assertStringContainsString('CAD -21.0000', $html);
        self::assertStringContainsString('CAD +24.0000 in increases, CAD -45.0000 in decreases', $html);
        self::assertStringContainsString('1 pay more, 2 pay less, 3 unchanged', $html);
        self::assertStringContainsString('Each customer’s total change is the sum of their rows.', $html);
        self::assertStringContainsString('CAD -0.00040002', $html);
        self::assertStringContainsString('1 increased, 2 decreased, 3 unchanged', $html);
        self::assertStringContainsString('This price list', $html);
        self::assertStringContainsString('Another price list or individual agreement', $html);
    }

    #[DataProvider('historyResultStates')]
    public function testHistoryFormAndResultsRequireOrderAccess(bool $orders, bool $empty, array $expected): void
    {
        $screen = $this->screen($orders ? [...self::PRICING_PERMISSIONS, self::ORDER_VIEW] : self::PRICING_PERMISSIONS);
        $result = $this->forecastResult('history');
        if ($empty) {
            $result['truncated'] = false;
            $result['rows'] = [];
        }
        $screen->setForecast(18, 'current', [
            'store_id' => 4, 'mode' => 'history', 'days' => 90, 'csv' => '',
        ], $result);
        $html = $this->render($screen);
        $xpath = $this->parse($html);
        $historyForm = '//form[contains(@action, "/pricelist/forecast")][input[@name="mode" and @value="history"]]';
        self::assertSame($orders ? 1.0 : 0.0, $xpath->evaluate('count(' . $historyForm . ')'));
        self::assertSame(0.0, $xpath->evaluate('count(' . $historyForm . '//textarea)'));
        self::assertSame($orders ? '90' : '', $xpath->evaluate('string(' . $historyForm . '//select[@name="days"]/option[@selected]/@value)'));
        $hint = $xpath->evaluate('string(' . $historyForm . '//*[@id="price-list-demand-days-hint"])');
        self::assertSame($orders, str_contains($hint, 'selected configurable variants'));
        self::assertSame($orders, str_contains($html, 'Demand impact results'));
        foreach ($expected as $message => $shown) {
            self::assertSame($shown, str_contains($html, $message));
        }
    }

    public static function historyResultStates(): iterable
    {
        $truncated = 'More than 100 order lines matched.';
        $empty = 'No qualifying purchases were found';
        $total = 'CAD 9007199254740997.00000000';
        $increases = 'CAD +24.0000 in increases';
        $customers = '1 pay more, 2 pay less, 3 unchanged';
        yield 'denied' => [false, false, [
            $truncated => false, $empty => false, $total => false, $increases => false, $customers => false,
        ]];
        yield 'permitted' => [true, false, [
            $truncated => true, $empty => false, $total => true, $increases => true, $customers => true,
        ]];
        yield 'no qualifying orders' => [true, true, [
            $truncated => false, $empty => true, $total => false, $increases => false, $customers => false,
        ]];
    }

    public function testHistoryUsesThirtyDaysByDefaultAndOffersOnlySupportedWindows(): void
    {
        $screen = $this->screen([...self::PRICING_PERMISSIONS, self::ORDER_VIEW]);
        $screen->setForecast(18, 'current', [
            'store_id' => 4, 'mode' => 'sample', 'days' => 30, 'csv' => self::SAMPLE,
        ], $this->forecastResult('sample'));
        $xpath = $this->parse($this->render($screen));
        $options = '//select[@name="days"]/option';
        self::assertSame('30', $xpath->evaluate('string(' . $options . '[@selected]/@value)'));
        self::assertSame(3.0, $xpath->evaluate('count(' . $options . '[@value="7" or @value="30" or @value="90"])'));
        self::assertSame(3.0, $xpath->evaluate('count(' . $options . ')'));
    }

    #[DataProvider('staleReviewStates')]
    public function testForecastCannotAttachToAnUnavailableRevision(array $changes, array $allowed): void
    {
        $screen = $this->screen($allowed, $changes);
        $screen->setForecast(18, 'current', [
            'store_id' => 4, 'mode' => 'sample', 'days' => 30, 'csv' => self::SAMPLE,
        ], $this->forecastResult('sample'));

        self::assertNull($screen->getForecast($screen->getDetail()));
        self::assertStringNotContainsString('Demand impact results', $this->render($screen));
    }

    public static function staleReviewStates(): iterable
    {
        yield 'different revision' => [['list_id' => 92], self::PRICING_PERMISSIONS];
        yield 'changed snapshot' => [['snapshot' => 'changed'], self::PRICING_PERMISSIONS];
        yield 'published' => [['status' => 'active'], self::PRICING_PERMISSIONS];
        yield 'invalid dependencies' => [['can_publish' => false], self::PRICING_PERMISSIONS];
        yield 'list permission revoked' => [[], [Forecast::ADMIN_RESOURCE]];
        yield 'agreement permission revoked' => [[], [Index::ADMIN_RESOURCE]];
    }

    private function screen(array $allowed, array $changes = []): PriceList
    {
        $screen = $this->getMockBuilder(PriceList::class)->disableOriginalConstructor()->onlyMethods([
            'getUrl', 'getFormKey', 'getImpactStores', 'getWebsiteName', 'isSubmittingAdmin',
        ])->getMock();
        $screen->method('getUrl')->willReturnCallback(static fn (string $route): string => '/admin/' . $route);
        $screen->method('getFormKey')->willReturn('form-key');
        $screen->method('getImpactStores')->willReturn([4 => __('Default Store View')]);
        $screen->method('getWebsiteName')->willReturn('Main Website');
        $screen->expects(self::once())->method('isSubmittingAdmin')->willReturn(false);
        $manager = $this->createMock(Manager::class);
        $manager->expects(self::once())->method('detail')->with(18)->willReturn($changes + [
            'list_id' => 18, 'status' => 'pending', 'snapshot' => 'current', 'can_publish' => true,
            'website_id' => 3, 'name' => 'Wholesale', 'code' => 'wholesale', 'revision' => 2,
            'currency_code' => 'CAD', 'created_at' => '2026-01-01 12:00:00', 'created_by' => 2,
            'previous_id' => 16, 'member_count' => 1, 'row_count' => 0, 'customer_ids' => [19], 'rows' => [],
            'changes' => [
                'higher_rows' => 0, 'added_customers' => [], 'removed_customers' => [], 'added_rows' => 0,
                'changed_rows' => 0, 'removed_rows' => 0, 'details' => [],
            ],
        ]);
        $request = $this->createStub(Http::class);
        $request->method('getParam')->willReturnMap([['list_id', null, '99'], ['new', null, '1']]);
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(
            static fn (string $resource): bool => in_array($resource, $allowed, true)
        );
        foreach (['_request' => $request, '_authorization' => $authorization, 'manager' => $manager] as $field => $value) {
            (new \ReflectionProperty(PriceList::class, $field))->setValue($screen, $value);
        }
        return $screen;
    }

    private function forecastResult(string $mode): array
    {
        return [
            'mode' => $mode, 'days' => $mode === 'history' ? 90 : 30, 'currency' => 'CAD', 'enabled' => true,
            'evaluated_at' => '2026-01-06 12:00:00', 'truncated' => $mode === 'history',
            'summary' => [
                'before' => '9007199254740997.00000000', 'after' => '9007199254740976.00000000',
                'difference' => '-21.0000', 'increase_amount' => '24.0000', 'decrease_amount' => '-45.0000',
                'increases' => 1, 'decreases' => 2, 'unchanged' => 3,
                'customers' => 6, 'customers_higher' => 1, 'customers_lower' => 2, 'customers_unchanged' => 3,
                'units' => '4.0002', 'occurrences' => 2,
            ],
            'rows' => [[
                'customer_id' => 19, 'sku' => self::UNTRUSTED_SKU, 'qty' => '2.0001', 'occurrences' => 2,
                'before' => '22.0001', 'after' => '22.0000', 'difference' => '-0.00040002',
                'before_source' => 'this_list', 'after_source' => 'other',
            ]],
        ];
    }

    private function render(PriceList $screen): string
    {
        $block = $this->createStub(Template::class);
        $block->method('getParentBlock')->willReturn($screen);
        $escaper = new Escaper();
        $inline = $this->createStub(InlineInterface::class);
        $inline->method('isAllowed')->willReturn(false);
        (new \ReflectionProperty($escaper, 'translateInline'))->setValue($escaper, $inline);
        (new \ReflectionProperty($escaper, 'escaper'))->setValue($escaper, new ZendEscaper());

        ob_start();
        try {
            include dirname(__DIR__, 3) . '/view/adminhtml/templates/pricelist-review.phtml';
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    private function parse(string $html): \DOMXPath
    {
        $document = new \DOMDocument();
        self::assertTrue($document->loadHTML('<meta charset="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING));
        return new \DOMXPath($document);
    }
}
