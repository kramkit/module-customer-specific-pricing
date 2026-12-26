<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Adminhtml;

use KramKit\CustomerSpecificPricing\Block\Adminhtml\PriceList;
use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Pricelist\Index;
use KramKit\CustomerSpecificPricing\Controller\Adminhtml\Pricelist\Simulate;
use KramKit\CustomerSpecificPricing\Model\PriceList\Manager;
use Magento\Backend\Block\Template;
use Magento\Framework\App\Request\Http;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Escaper;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\UrlInterface;
use Magento\Framework\ZendEscaper;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PriceListViewTest extends TestCase
{
    public function testHistoryKeepsAllFiltersAcrossPagination(): void
    {
        $filters = [
            'page' => '2',
            'website_id' => '3',
            'code' => 'wholesale',
            'customer_id' => '19',
            'sku' => ' SKU-Ü/2 ',
            'status' => 'active'
        ];
        $manager = $this->createMock(Manager::class);
        $manager->expects(self::once())->method('search')->with(2, 3, 'wholesale', 19, ' SKU-Ü/2 ', 'active')
            ->willReturn(array_fill(0, 26, ['list_id' => 18]));
        $url = $this->createMock(UrlInterface::class);
        $url->expects(self::once())->method('getUrl')->with('customerpricing/pricelist/index', [
            '_query' => array_replace($filters, ['page' => 3])
        ])->willReturn('/admin/customerpricing/pricelist/index?sku=%20SKU-%C3%9C%2F2%20&page=3');
        $block = $this->historyBlock($filters, $manager);
        (new \ReflectionProperty($block, '_urlBuilder'))->setValue($block, $url);

        self::assertCount(25, $block->getHistory());
        self::assertTrue($block->hasNextPage());
        self::assertCount(25, $block->getHistory());
        self::assertStringContainsString('sku=%20SKU-%C3%9C%2F2%20', $block->getPageUrl(3));
    }

    #[DataProvider('invalidHistoryFilters')]
    public function testHistoryRejectsInvalidFiltersBeforeSearching(array $filters): void
    {
        $manager = $this->createMock(Manager::class);
        $manager->expects(self::never())->method('search');
        $block = $this->historyBlock($filters, $manager);

        self::assertSame([], $block->getHistory());
        self::assertNotNull($block->getError());
    }

    public static function invalidHistoryFilters(): iterable
    {
        yield 'zero customer' => [['customer_id' => '0']];
        yield 'overflowing customer' => [['customer_id' => '4294967296']];
        yield 'unknown status' => [['status' => 'published']];
        yield 'partial status' => [['status' => 'activ']];
        yield 'malformed SKU filter' => [['sku' => ['ITEM-001']]];
    }

    public function testHistoryRendersTheSelectedFiltersAndEscapesTheExactSku(): void
    {
        $sku = ' "><script> ';
        $manager = $this->createMock(Manager::class);
        $manager->expects(self::once())->method('search')->with(1, null, null, 19, $sku, 'active')->willReturn([]);
        $block = $this->historyBlock(['customer_id' => '19', 'sku' => $sku, 'status' => 'active'], $manager);
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturn(false);
        (new \ReflectionProperty($block, '_authorization'))->setValue($block, $authorization);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getWebsites')->willReturn([]);
        (new \ReflectionProperty($block, '_storeManager'))->setValue($block, $storeManager);
        $url = $this->createStub(UrlInterface::class);
        $url->method('getUrl')->willReturn('/admin/customerpricing/pricelist/index');
        (new \ReflectionProperty($block, '_urlBuilder'))->setValue($block, $url);
        $escaper = $this->createEscaper();

        ob_start();
        try {
            include dirname(__DIR__, 3) . '/view/adminhtml/templates/pricelist.phtml';
            $html = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertStringContainsString('name="customer_id"', $html);
        self::assertStringContainsString('value="19"', $html);
        self::assertStringContainsString('name="sku"', $html);
        self::assertStringContainsString('value="' . $escaper->escapeHtmlAttr($sku) . '"', $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringContainsString('name="status"', $html);
        self::assertStringContainsString('value="active" selected', $html);
        self::assertSame(6, substr_count($html, '<option value=') - 1);
    }

    public function testActiveRevisionDraftPreservesAssignmentsAndRoundTripsQuotedCsv(): void
    {
        $request = $this->createStub(Http::class);
        $request->method('getParam')->willReturnMap([['revise_id', null, '18']]);
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturn(true);
        $manager = $this->createMock(Manager::class);
        $manager->expects(self::once())->method('detail')->with(18)->willReturn([
            'status' => 'active',
            'list_id' => 18,
            'website_id' => 3,
            'code' => 'wholesale',
            'name' => 'Wholesale',
            'currency_code' => 'CAD',
            'customer_ids' => [19, 23],
            'rows' => [[
                'agreement_id' => 51, 'sku' => 'ITEM-A,FR', 'min_qty' => '1.0000', 'price_type' => 'fixed',
                'price_value' => '12.5000', 'starts_at' => null, 'ends_at' => null, 'reference' => 'Terms "A"'
            ]]
        ]);
        $block = (new \ReflectionClass(PriceList::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($block, '_request'))->setValue($block, $request);
        (new \ReflectionProperty($block, '_authorization'))->setValue($block, $authorization);
        (new \ReflectionProperty($block, 'manager'))->setValue($block, $manager);

        self::assertSame('editor', $block->getScreen());
        $draft = $block->getDraft();
        self::assertSame('18', $draft['previous_id']);
        self::assertSame('19, 23', $draft['customer_ids']);
        [$header, $row] = explode("\n", $draft['csv']);
        self::assertSame(PriceList::CSV_COLUMNS, str_getcsv($header, escape: ''));
        self::assertSame(
            ['ITEM-A,FR', '1.0000', 'fixed', '12.5000', '', '', 'Terms "A"'],
            str_getcsv($row, escape: '')
        );
    }

    #[DataProvider('reviewCapabilities')]
    public function testReviewEscapesStoredValuesAndRendersOnlyAvailableDecisionForms(
        bool $isAuthor,
        bool $canDecide,
        bool $canPublish,
        string $status,
        array $expectedDecisions,
        bool $canSimulate = false
    ): void {
        $untrusted = '"><script>alert(1)</script>';
        $screen = $this->createStub(PriceList::class);
        $screen->method('getDetail')->willReturn([
            'name' => $untrusted,
            'code' => $untrusted,
            'list_id' => 18,
            'revision' => 2,
            'website_id' => 3,
            'currency_code' => 'CAD',
            'created_by' => 7,
            'created_at' => '2026-01-01 12:00:00',
            'member_count' => 1,
            'row_count' => 1,
            'previous_id' => 16,
            'status' => $status,
            'snapshot' => 'revision-snapshot',
            'can_publish' => $canPublish,
            'customer_ids' => [19],
            'rows' => [[
                'agreement_id' => 45,
                'sku' => $untrusted,
                'min_qty' => '1.0000',
                'reference' => $untrusted
            ]],
            'changes' => [
                'added_customers' => [], 'removed_customers' => [33], 'added_rows' => 0, 'changed_rows' => 0,
                'removed_rows' => 1, 'higher_rows' => 1, 'details' => [[
                    'sku' => $untrusted, 'min_qty' => '1.0000', 'starts_at' => null,
                    'kind' => 'removed', 'risk' => true,
                    'before' => ['ends_at' => null, 'reference' => $untrusted], 'after' => null
                ]]
            ]
        ]);
        $screen->method('getWebsiteName')->willReturn($untrusted);
        $screen->method('getUrl')->willReturnCallback(
            static fn (string $route, array $parameters = []): string => '/admin/' . $route . '?' . http_build_query($parameters)
        );
        $screen->method('getFormKey')->willReturn('form-key');
        $screen->method('isSubmittingAdmin')->willReturn($isAuthor);
        $screen->method('canDecide')->willReturn($canDecide);
        $screen->method('needsIncreaseApproval')->willReturn(true);
        $screen->method('canSimulate')->willReturn($canSimulate);
        $screen->method('getImpactStores')->willReturn([4 => $untrusted]);
        $screen->method('getImpact')->willReturn([
            'input' => ['store_id' => 4, 'customer_id' => 19, 'sku' => $untrusted, 'qty' => '2'],
            'result' => [
                'currency' => 'CAD', 'enabled' => false, 'evaluated_at' => '2026-01-06 12:00:00',
                'before' => ['price' => 8.0, 'source' => 'this_list'],
                'after' => ['price' => 9.0, 'source' => 'native'],
                'difference' => 1.0,
            ],
        ]);
        $screen->method('getImpactAmount')->willReturnCallback(
            static fn (string $currency, float $price, bool $signed = false) => __(
                '%1 %2',
                $currency,
                ($signed ? '+' : '') . number_format($price, 4, '.', '')
            )
        );
        $block = $this->createStub(Template::class);
        $block->method('getParentBlock')->willReturn($screen);
        $escaper = $this->createEscaper();

        ob_start();
        try {
            include dirname(__DIR__, 3) . '/view/adminhtml/templates/pricelist-review.phtml';
            $html = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringContainsString('list_id=16', $html);
        self::assertStringContainsString('>45</td>', $html);
        self::assertSame(count($expectedDecisions), substr_count($html, 'name="confirm" value="1" required'));
        $forms = count($expectedDecisions) + ($canSimulate ? 2 : 0);
        self::assertSame($forms, substr_count($html, 'name="form_key" value="form-key"'));
        self::assertSame($forms, substr_count($html, 'name="snapshot" value="revision-snapshot"'));
        self::assertSame($canSimulate, str_contains($html, 'customerpricing/pricelist/simulate'));
        if ($canSimulate) {
            self::assertStringContainsString('name="sku" type="text"', $html);
            self::assertStringContainsString('value="' . $escaper->escapeHtmlAttr($untrusted) . '" required', $html);
            self::assertStringContainsString('value="4" selected', $html);
            self::assertStringContainsString('CAD +1.0000', $html);
            self::assertStringContainsString('Customer-specific pricing is disabled for this store view.', $html);
        }
        foreach ($expectedDecisions as $decision) {
            self::assertStringContainsString('name="decision" value="' . $decision . '"', $html);
        }
        self::assertSame(
            in_array('publish', $expectedDecisions, true),
            str_contains($html, 'name="approve_increase" value="1" required')
        );
    }

    public static function reviewCapabilities(): iterable
    {
        yield 'publisher' => [false, true, true, 'pending', ['publish', 'reject']];
        yield 'author' => [true, true, true, 'pending', []];
        yield 'view-only' => [false, false, true, 'pending', []];
        yield 'view lists and pricing' => [true, false, true, 'pending', [], true];
        yield 'unavailable dependencies' => [false, true, false, 'pending', ['reject']];
        yield 'active' => [false, true, false, 'active', ['retire']];
        yield 'retired' => [false, true, false, 'retired', []];
    }

    #[DataProvider('simulationDisplayStates')]
    public function testSimulationDisplaysOnlyForTheMatchingValidDraftAndJointPermissions(
        array $changes,
        array $allowed,
        bool $expected
    ): void {
        $review = $changes + ['list_id' => 18, 'snapshot' => 's1', 'status' => 'pending', 'can_publish' => true];
        $manager = $this->createMock(Manager::class);
        $manager->expects(self::once())->method('detail')->with(18)->willReturn($review);
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(
            static fn (string $resource): bool => in_array($resource, $allowed, true)
        );
        $block = $this->historyBlock(['list_id' => '99', 'new' => '1'], $manager);
        (new \ReflectionProperty($block, '_authorization'))->setValue($block, $authorization);
        self::assertNull($block->getImpact($review));
        $block->setImpact(18, 's1', ['customer_id' => 19], ['difference' => 1.0]);
        self::assertSame('review', $block->getScreen());
        self::assertSame($review, $block->getDetail());
        self::assertSame($expected, $block->getImpact($review) !== null);
    }

    public static function simulationDisplayStates(): iterable
    {
        $both = [Index::ADMIN_RESOURCE, Simulate::ADMIN_RESOURCE];
        yield 'same revision' => [[], $both, true];
        yield 'replacement snapshot' => [['snapshot' => 's2'], $both, false];
        yield 'different list' => [['list_id' => 17], $both, false];
        yield 'published' => [['status' => 'active'], $both, false];
        yield 'invalid dependencies' => [['can_publish' => false], $both, false];
        yield 'lists only' => [[], [Index::ADMIN_RESOURCE], false];
        yield 'agreements only' => [[], [Simulate::ADMIN_RESOURCE], false];
    }

    private function historyBlock(array $parameters, Manager $manager): PriceList
    {
        $request = $this->createStub(Http::class);
        $request->method('getParam')->willReturnCallback(
            static fn (string $name, mixed $default = null): mixed => $parameters[$name] ?? $default
        );
        $block = (new \ReflectionClass(PriceList::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($block, '_request'))->setValue($block, $request);
        (new \ReflectionProperty($block, 'manager'))->setValue($block, $manager);
        return $block;
    }

    private function createEscaper(): Escaper
    {
        $escaper = new Escaper();
        $inline = $this->createStub(InlineInterface::class);
        $inline->method('isAllowed')->willReturn(false);
        (new \ReflectionProperty($escaper, 'translateInline'))->setValue($escaper, $inline);
        (new \ReflectionProperty($escaper, 'escaper'))->setValue($escaper, new ZendEscaper());
        return $escaper;
    }
}
