<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Account;

use KramKit\CustomerSpecificPricing\Model\QuickOrder\Sheet;
use KramKit\CustomerSpecificPricing\Model\QuickOrder\Submission;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QuickOrderSubmissionTest extends TestCase
{
    public function testEmptyFileFieldDoesNotOverridePastedSheet(): void
    {
        $sheet = " SKU A \t2.125\n";
        $file = ['name' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0];
        self::assertSame($sheet, $this->submission()->sheet($this->request(['sheet' => $sheet], $file)));
    }

    public function testVisibleRowsPreserveQuotedUnicodeSkuAndSkipBlankQuantities(): void
    {
        $rows = [
            ['sku' => ' Café, "器具" ', 'qty' => '002.1250'],
            ['sku' => 'SKIPPED', 'qty' => ''],
            ['sku' => 'Second SKU', 'qty' => '1'],
        ];
        $sheet = $this->submission()->sheet($this->request(['rows' => $rows]));
        self::assertSame("\" Café, \"\"器具\"\" \",\"002.1250\"\n\"Second SKU\",\"1\"\n", $sheet);
        $parsed = (new Sheet())->parse($sheet);
        self::assertSame([' Café, "器具" ', 'Second SKU'], array_column($parsed, 'sku'));
        self::assertSame([1, 2], array_column($parsed, 'line'));
    }

    public function testMixedStructuredRowsRetainTheirExactParentAndSkipBlankQuantities(): void
    {
        $rows = [
            ['sku' => 'sku', 'qty' => '2.5', 'parent_sku' => ' Parent, "Größe" '],
            ['sku' => 'UNSELECTED', 'qty' => '', 'parent_sku' => 'OTHER'],
            ['sku' => 'SINGLE', 'qty' => '1'],
        ];
        $sheet = $this->submission()->sheet($this->request(['rows' => $rows]));
        self::assertSame([
            ['sku' => 'sku', 'qty' => '2.5', 'line' => 2, 'parent_sku' => ' Parent, "Größe" '],
            ['sku' => 'SINGLE', 'qty' => '1', 'line' => 3],
        ], (new Sheet())->parse($sheet));
    }

    #[DataProvider('invalidSources')]
    public function testInvalidSourcesAreRejected(array $post, mixed $file, string $message): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage($message);
        $this->submission()->sheet($this->request($post, $file));
    }

    public static function invalidSources(): iterable
    {
        $row = ['sku' => 'SKU', 'qty' => '1'];
        yield 'missing' => [[], null, 'Choose one source'];
        yield 'array sheet' => [['sheet' => ['SKU,1']], null, 'Choose one source'];
        yield 'mixed pasted and visible rows' => [['sheet' => 'SKU,1', 'rows' => [$row]], null, 'Choose one source'];
        yield 'failed upload does not fall back to paste' => [
            ['sheet' => 'SKU,1'], ['error' => UPLOAD_ERR_PARTIAL], 'Choose one source',
        ];
        yield 'upload body impersonation' => [['upload' => 'SKU,1'], null, 'Choose one source'];
        yield 'multiple files' => [['sheet' => ''], ['error' => [UPLOAD_ERR_OK]], 'The file upload failed'];
        yield 'invalid extension' => [[], ['name' => 'prices.xlsx', 'error' => UPLOAD_ERR_OK], 'extension'];
        yield 'ordinary local file' => [
            [], ['name' => 'prices.CSV', 'tmp_name' => __FILE__, 'error' => UPLOAD_ERR_OK],
            'uploaded file could not be verified',
        ];
        yield 'over server limit' => [[], ['error' => UPLOAD_ERR_INI_SIZE], 'server upload limit'];
        yield 'non-list rows' => [['rows' => [2 => $row]], null, 'no more than 20 product rows'];
        yield 'too many rows' => [['rows' => array_fill(0, 21, $row)], null, 'no more than 20 product rows'];
        yield 'blank quantities' => [['rows' => [['sku' => 'SKU', 'qty' => '']]], null, 'quantity for at least one'];
        yield 'newline in SKU' => [['rows' => [['sku' => "SKU\nOTHER,2", 'qty' => '1']]], null, 'rows are invalid'];
        yield 'control in quantity' => [['rows' => [['sku' => 'SKU', 'qty' => "1\t2"]]], null, 'rows are invalid'];
        yield 'non string quantity' => [['rows' => [['sku' => 'SKU', 'qty' => 1]]], null, 'rows are invalid'];
        yield 'header disguised as a product row' => [
            ['rows' => [['sku' => 'sku', 'qty' => 'qty'], $row]], null, 'positive quantity',
        ];
        yield 'extra row key' => [['rows' => [$row + ['customer_id' => '8']]], null, 'rows are invalid'];
        yield 'extra variant row key' => [
            ['rows' => [$row + ['parent_sku' => 'PARENT', 'customer_id' => '8']]], null, 'rows are invalid',
        ];
        yield 'non-string parent SKU' => [['rows' => [$row + ['parent_sku' => ['PARENT']]]], null, 'rows are invalid'];
        yield 'null parent SKU' => [['rows' => [$row + ['parent_sku' => null]]], null, 'rows are invalid'];
        yield 'control in parent SKU' => [['rows' => [$row + ['parent_sku' => "PARENT\n2"]]], null, 'rows are invalid'];
        yield 'non-UTF-8 SKU' => [['rows' => [['sku' => "\xFF", 'qty' => '1']]], null, 'rows are invalid'];
    }

    public function testFormKeyAndTokenAreReadOnlyFromThePostBody(): void
    {
        $key = 'SessionFormKey01';
        $token = str_repeat('a', 64);
        $submission = $this->submission($key);
        $request = $this->request(['form_key' => $key, 'token' => $token]);
        self::assertTrue($submission->hasValidFormKey($request));
        self::assertSame($token, $submission->token($request));

        $request = $this->request(query: ['form_key' => $key, 'token' => $token]);
        self::assertFalse($submission->hasValidFormKey($request));
        self::assertNull($submission->token($request));

        foreach ([[$token], strtoupper($token), $token . "\n", substr($token, 1)] as $invalid) {
            $request = $this->request(['form_key' => [$key], 'token' => $invalid]);
            self::assertFalse($submission->hasValidFormKey($request));
            self::assertNull($submission->token($request));
        }
    }

    private function request(array $post = [], mixed $file = null, array $query = []): Http
    {
        $request = $this->createStub(Http::class);
        $request->method('getPostValue')->willReturnCallback(static fn ($name) => $post[$name] ?? null);
        $request->method('getFiles')->willReturn($file);
        $request->method('getQueryValue')->willReturnCallback(static fn ($name) => $query[$name] ?? null);
        $request->method('getParam')->willReturnCallback(static fn ($name) => $query[$name] ?? $post[$name] ?? null);
        return $request;
    }

    private function submission(string $currentKey = 'SessionFormKey01'): Submission
    {
        $formKey = $this->createStub(FormKey::class);
        $formKey->method('getFormKey')->willReturn($currentKey);
        return new Submission($formKey);
    }
}
