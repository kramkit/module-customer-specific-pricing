<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Adminhtml;

use KramKit\CustomerSpecificPricing\Block\Adminhtml\Expiry;
use Magento\Framework\Escaper;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\ZendEscaper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExpiryTemplateTest extends TestCase
{
    #[DataProvider('permissions')]
    public function testOwnerSpecificActionsAndUnsafeTextAreRenderedSafely(bool $manage, bool $bulk, bool $lists): void
    {
        $untrusted = 'Ü <script>alert(1)</script>';
        $row = [
            'agreement_id' => 7, 'customer_id' => 4, 'sku' => $untrusted, 'min_qty' => '3.0000',
            'ends_at' => '2099-01-02 10:00:00', 'external_source' => null, 'price_list_id' => null,
            'list_code' => null, 'list_revision' => null
        ];
        $rows = [$row, array_replace($row, ['agreement_id' => 8, 'external_source' => $untrusted])];
        $options = ['all' => __('All price types'), 'manual' => __('Manual agreements'), 'external' => __('Externally managed agreements')];
        if ($lists) {
            $rows[] = array_replace($row, [
                'agreement_id' => 9, 'customer_id' => null, 'price_list_id' => 20, 'list_code' => $untrusted,
                'list_revision' => 3
            ]);
            $options['shared'] = __('Shared price list rows');
        }

        $block = $this->createPartialMock(Expiry::class, [
            'getViewData', 'getWebsiteOptions', 'getTypeOptions', 'canManage', 'canManageBulk',
            'getUrl', 'getPageUrl', 'getWorkbenchUrl'
        ]);
        $block->expects(self::once())->method('getViewData')->willReturn([
            'filters' => ['website_id' => 4, 'days' => 7, 'type' => 'all'],
            'error' => null,
            'report' => [
                'rows' => $rows, 'counts' => ['manual' => 25, 'external' => 26, 'shared' => $lists ? 2 : 0, 'total' => $lists ? 53 : 51],
                'page' => 2, 'pages' => 3, 'as_of' => '2099-01-01 00:00:00', 'cutoff' => '2099-01-08 00:00:00'
            ]
        ]);
        $block->method('getWebsiteOptions')->willReturn([4 => $untrusted]);
        $block->method('getTypeOptions')->willReturn($options);
        $block->method('canManage')->willReturn($manage);
        $block->method('canManageBulk')->willReturn($bulk);
        $block->method('getPageUrl')->willReturnCallback(static fn (int $page): string => '/expiry?page=' . $page);
        $block->method('getWorkbenchUrl')->willReturn('/workbench?website_id=4&expires_within=7');
        $block->method('getUrl')->willReturnCallback(static function (string $route, array $params = []): string {
            return '/admin/' . $route . ($params ? '?' . http_build_query($params) : '');
        });

        $escaper = new Escaper();
        $inline = $this->createStub(InlineInterface::class);
        $inline->method('isAllowed')->willReturn(false);
        (new \ReflectionProperty($escaper, 'translateInline'))->setValue($escaper, $inline);
        (new \ReflectionProperty($escaper, 'escaper'))->setValue($escaper, new ZendEscaper());
        ob_start();
        try {
            include dirname(__DIR__, 3) . '/view/adminhtml/templates/expiry.phtml';
            $html = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertStringNotContainsString('<script', $html);
        self::assertStringContainsString('Managed by Ü &lt;script&gt;', $html);
        self::assertStringContainsString('agreement_id=7', $html);
        self::assertStringContainsString('agreement_id=8', $html);
        self::assertStringContainsString('datetime="2099-01-02T10:00:00Z"', html_entity_decode($html));
        self::assertStringContainsString('href="/expiry?page=1"', $html);
        self::assertStringContainsString('href="/expiry?page=3"', $html);
        self::assertSame($manage, str_contains($html, 'renew_id=7'));
        self::assertStringNotContainsString('renew_id=8', $html);
        self::assertStringNotContainsString('renew_id=9', $html);
        self::assertSame($bulk, str_contains($html, 'expires_within=7'));
        self::assertSame($lists, str_contains($html, 'value="shared"'));
        self::assertSame($lists, str_contains($html, 'list_id=20'));
        self::assertSame($lists, str_contains($html, ', revision 3'));
        self::assertStringNotContainsString('agreement_id=9', $html);
    }

    public static function permissions(): iterable
    {
        yield 'view only' => [false, false, false];
        yield 'manual renewal' => [true, false, false];
        yield 'shared lists without manual renewal' => [false, false, true];
        yield 'all permissions' => [true, true, true];
    }
}
