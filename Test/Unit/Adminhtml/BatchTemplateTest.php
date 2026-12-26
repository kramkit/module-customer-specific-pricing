<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Adminhtml;

use KramKit\CustomerSpecificPricing\Block\Adminhtml\Batch;
use Magento\Framework\Escaper;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\ZendEscaper;
use PHPUnit\Framework\TestCase;

final class BatchTemplateTest extends TestCase
{
    public function testRendersEscapedPreviewAndConfirmationForms(): void
    {
        $untrusted = '"><script>alert(1)</script>';
        $block = $this->createStub(Batch::class);
        $block->method('getImportReview')->willReturn([
            'count' => 1,
            'sample' => [['row' => 2, 'input' => ['sku' => $untrusted, 'reference' => $untrusted]]],
            'token' => 'import-review-token',
            'digest' => 'server-only-digest'
        ]);
        $block->method('getUndoReview')->willReturn([
            'batch_id' => '0123456789abcdef0123456789abcdef',
            'count' => 1,
            'token' => 'undo-review-token'
        ]);
        $block->method('getWebsiteOptions')->willReturn([2 => $untrusted]);
        $block->method('getFilter')->willReturnMap([['website_id', '2'], ['batch_id', $untrusted]]);
        $block->method('getFormKey')->willReturn('form-key');
        $block->method('getUrl')->willReturnCallback(static fn (string $route): string => '/admin/' . $route);
        $block->method('getPageNumber')->willReturn(1);

        $escaper = new Escaper();
        $inline = $this->createStub(InlineInterface::class);
        $inline->method('isAllowed')->willReturn(false);
        (new \ReflectionProperty($escaper, 'translateInline'))->setValue($escaper, $inline);
        (new \ReflectionProperty($escaper, 'escaper'))->setValue($escaper, new ZendEscaper());
        ob_start();
        try {
            include dirname(__DIR__, 3) . '/view/adminhtml/templates/batch.phtml';
            $html = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('server-only-digest', $html);
        self::assertStringContainsString('name="token" value="import-review-token"', $html);
        self::assertStringContainsString('name="token" value="undo-review-token"', $html);
        self::assertSame(2, substr_count($html, 'name="confirm" value="1" required'));
        self::assertSame(3, substr_count($html, 'name="form_key" value="form-key"'));
    }
}
