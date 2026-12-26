<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Adminhtml;

use KramKit\CustomerSpecificPricing\Block\Adminhtml\BulkRenewal;
use Magento\Framework\Escaper;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\ZendEscaper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BulkRenewalTemplateTest extends TestCase
{
    #[DataProvider('permissions')]
    public function testReviewEscapesBuyerAndSkuAndUsesSeparateIncreaseAcknowledgement(bool $canApprove): void
    {
        $untrusted = 'Acme <script>alert(1)</script>';
        $block = $this->createPartialMock(BulkRenewal::class, [
            'getReview', 'getDraft', 'getFormKey', 'getUrl', 'canApproveIncrease'
        ]);
        $block->expects(self::once())->method('canApproveIncrease')->willReturn($canApprove);
        $block->method('getReview')->willReturn([
            'rows' => [[
                'agreement_id' => 7, 'customer_name' => $untrusted, 'old_price_value' => '20.0000', 'price_change' => 1,
                'terms' => [
                    'customer_id' => 3, 'website_id' => 2, 'sku' => $untrusted, 'currency_code' => 'USD',
                    'min_qty' => '1.0000', 'price_type' => 'percent', 'price_value' => '16.0000',
                    'starts_at' => '2099-01-01 00:00:00'
                ]
            ]],
            'reviews' => [7 => ['snapshot' => 'only-on-server']],
            'ends_at' => '2099-02-01 00:00:00',
            'increases' => 1,
            'token' => 'review-token'
        ]);
        $block->method('getDraft')->willReturn(['agreement_ids' => '7']);
        $block->method('getFormKey')->willReturn('form-key');
        $block->method('getUrl')->willReturnCallback(static fn (string $route): string => '/admin/' . $route);

        $escaper = new Escaper();
        $inline = $this->createStub(InlineInterface::class);
        $inline->method('isAllowed')->willReturn(false);
        (new \ReflectionProperty($escaper, 'translateInline'))->setValue($escaper, $inline);
        (new \ReflectionProperty($escaper, 'escaper'))->setValue($escaper, new ZendEscaper());
        ob_start();
        try {
            include dirname(__DIR__, 3) . '/view/adminhtml/templates/bulk-renewal.phtml';
            $html = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertSame(2, substr_count($html, '&lt;script&gt;'));
        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('only-on-server', $html);
        self::assertStringContainsString('20.0000% off regular price', $html);
        self::assertStringContainsString('16.0000% off regular price', $html);
        self::assertStringContainsString('Potential increase', $html);
        self::assertSame($canApprove, str_contains($html, 'name="review_token" value="review-token"'));
        self::assertSame($canApprove, str_contains($html, 'name="confirm" value="1" required'));
        self::assertSame($canApprove, str_contains($html, 'name="approve_increase" value="1" required'));
        self::assertSame($canApprove ? 2 : 1, substr_count($html, 'name="form_key" value="form-key"'));
    }

    public static function permissions(): iterable
    {
        yield 'approver' => [true];
        yield 'manager without approval permission' => [false];
    }
}
