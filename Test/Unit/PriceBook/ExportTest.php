<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\PriceBook;

use KramKit\CustomerSpecificPricing\Controller\Account\Export;
use KramKit\CustomerSpecificPricing\Model\PriceBook\Book;
use KramKit\CustomerSpecificPricing\Model\PriceBook\Csv;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class ExportTest extends TestCase
{
    private Http $request;
    private Session $session;
    private Validator $formKey;
    private Book $book;
    private Csv $csv;
    private Raw $result;
    private Export $controller;
    private array $body = [];
    private array $query = [];
    private array $headers = [];
    private ?int $status = null;
    private string $contents = '';

    protected function setUp(): void
    {
        $this->request = $this->createMock(Http::class);
        $this->session = $this->createMock(Session::class);
        $this->formKey = $this->createMock(Validator::class);
        $this->book = $this->createMock(Book::class);
        $this->csv = $this->createMock(Csv::class);
        $this->result = $this->createMock(Raw::class);
        $factory = $this->createMock(RawFactory::class);
        $factory->method('create')->willReturn($this->result);
        $this->result->method('setHeader')->willReturnCallback(function ($name, $value, $replace) {
            self::assertTrue($replace);
            $this->headers[$name] = $value;
            return $this->result;
        });
        $this->result->method('setHttpResponseCode')->willReturnCallback(function ($status) {
            $this->status = $status;
            return $this->result;
        });
        $this->result->method('setContents')->willReturnCallback(function ($contents) {
            $this->contents = $contents;
            return $this->result;
        });
        $this->request->method('getPostValue')->willReturnCallback(fn ($key, $default = null) => $this->body[$key] ?? $default);
        $this->request->method('getParam')->willReturnCallback(fn ($key, $default = null) => $this->query[$key] ?? $this->body[$key] ?? $default);
        $this->controller = new Export($this->request, $this->session, $this->formKey, $factory, $this->book, $this->csv);
    }

    public function testNonPostReturnsPrivateMethodErrorWithoutLoadingPrices(): void
    {
        $this->request->method('isPost')->willReturn(false);
        $this->book->expects(self::never())->method('page');
        self::assertTrue($this->controller->validateForCsrf($this->request));
        $this->execute();
        self::assertSame(405, $this->status);
        self::assertSame('POST', $this->headers['Allow']);
    }

    #[DataProvider('invalidKeys')]
    public function testRequiresValidPostBodyFormKey(array $body, array $query, bool $valid): void
    {
        $this->request->method('isPost')->willReturn(true);
        $this->body = $body;
        $this->query = $query;
        $this->formKey->method('validate')->willReturn($valid);
        $this->book->expects(self::never())->method('page');
        $this->book->expects(self::never())->method('download');
        self::assertFalse($this->controller->validateForCsrf($this->request));
        $this->execute();
        self::assertSame(403, $this->status);
    }

    public static function invalidKeys(): array
    {
        return [
            'missing' => [[], [], false],
            'query only' => [[], ['form_key' => 'KEY'], true],
            'array body' => [['form_key' => ['KEY']], [], true],
            'different query key' => [['form_key' => 'KEY'], ['form_key' => 'OTHER'], true],
            'invalid Magento key' => [['form_key' => 'KEY'], [], false],
            'all scope invalid key' => [['form_key' => 'KEY', 'scope' => 'all'], [], false],
        ];
    }

    public function testFrameworkCsrfErrorAlsoUsesPrivateHeaders(): void
    {
        $exception = $this->controller->createCsrfValidationException($this->request);
        self::assertSame($this->result, $exception->getReplaceResult());
        self::assertSame(403, $this->status);
        $this->assertPrivate();
    }

    public function testGuestCannotExport(): void
    {
        $this->validRequest(false);
        $this->book->expects(self::never())->method('page');
        $this->execute();
        self::assertSame(401, $this->status);
    }

    #[DataProvider('invalidInputs')]
    public function testRejectsMalformedPostInputs(array $body): void
    {
        $this->validRequest();
        $this->body += $body;
        $this->book->expects(self::never())->method('page');
        $this->book->expects(self::never())->method('download');
        $this->execute();
        self::assertSame(400, $this->status);
    }

    public static function invalidInputs(): array
    {
        return [
            [['qty' => ['1']]], [['sku' => ['A']]], [['after' => []]], [['after' => 1]],
            [['after' => '-1']], [['after' => '01']], [['after' => '4294967296']], [['after' => '1e2']],
            [['scope' => []]], [['scope' => '']], [['scope' => 'ALL']], [['scope' => 'other']],
            [['scope' => 'all', 'after' => '-1']], [['scope' => 'all', 'after' => []]],
            [['scope' => 'all', 'after' => '4294967296']], [['scope' => 'all', 'qty' => []]],
        ];
    }

    public function testExportsOnlySessionCustomersBoundedPageAndBodyInputs(): void
    {
        $this->validRequest();
        $this->body += ['qty' => '1.0001', 'sku' => 'Ä', 'after' => '4294967295', 'customer_id' => '99', 'page_size' => '999'];
        $this->query = ['qty' => '999', 'sku' => 'OTHER', 'after' => '9', 'customer_id' => '99'];
        $page = ['items' => []];
        $this->book->expects(self::once())->method('page')->with(7, '1.0001', 'Ä', 4294967295, 20)->willReturn($page);
        $this->csv->expects(self::once())->method('render')->with($page)->willReturn('SAFE CSV');
        self::assertTrue($this->controller->validateForCsrf($this->request));
        $this->execute();
        self::assertSame('SAFE CSV', $this->contents);
        self::assertSame('text/csv; charset=UTF-8', $this->headers['Content-Type']);
        self::assertSame('attachment; filename="my-prices.csv"', $this->headers['Content-Disposition']);
    }

    public function testDefaultsToFirstPageAtOneUnit(): void
    {
        $this->validRequest();
        $this->book->expects(self::once())->method('page')->with(7, '1', '', 0, 20)->willReturn(['items' => []]);
        $this->csv->method('render')->willReturn('CSV');
        $this->execute();
    }

    public function testExplicitPageScopeRetainsBoundedExport(): void
    {
        $this->validRequest();
        $this->body += ['scope' => 'page', 'after' => '12'];
        $this->book->expects(self::never())->method('download');
        $this->book->expects(self::once())->method('page')->with(7, '1', '', 12, 20)->willReturn(['items' => []]);
        $this->csv->method('render')->willReturn('CSV');
        $this->execute();
    }

    public function testAllScopeUsesSessionCustomerAndBodyOptionsWithoutPageCursor(): void
    {
        $this->validRequest();
        $this->body += ['scope' => 'all', 'qty' => '2.0001', 'sku' => 'Ä', 'after' => '4294967295', 'customer_id' => '99'];
        $this->query = ['scope' => 'page', 'qty' => '999', 'sku' => 'OTHER', 'customer_id' => '99'];
        $page = ['items' => []];
        $this->book->expects(self::never())->method('page');
        $this->book->expects(self::once())->method('download')->with(7, '2.0001', 'Ä')->willReturn($page);
        $this->csv->expects(self::once())->method('render')->with($page)->willReturn('ALL CSV');
        $this->execute();
        self::assertSame('ALL CSV', $this->contents);
        self::assertSame('text/csv; charset=UTF-8', $this->headers['Content-Type']);
    }

    public function testAllScopeCannotBeEnabledByQueryParameter(): void
    {
        $this->validRequest();
        $this->query = ['scope' => 'all'];
        $this->book->expects(self::never())->method('download');
        $this->book->expects(self::once())->method('page')->with(7, '1', '', 0, 20)->willReturn(['items' => []]);
        $this->csv->method('render')->willReturn('PAGE CSV');
        $this->execute();
        self::assertSame('PAGE CSV', $this->contents);
    }

    public function testAllScopeGuestCannotDownload(): void
    {
        $this->validRequest(false);
        $this->body += ['scope' => 'all'];
        $this->book->expects(self::never())->method('download');
        $this->execute();
        self::assertSame(401, $this->status);
    }

    public function testOversizedAllDownloadOffersSafePageOrSkuGuidance(): void
    {
        $this->validRequest();
        $this->body += ['scope' => 'all'];
        $this->book->expects(self::once())->method('download')->with(7, '1', '')
            ->willThrowException(new LocalizedException(__('PRIVATE download limit')));
        $this->csv->expects(self::never())->method('render');
        $this->execute();
        self::assertSame(400, $this->status);
        self::assertSame(
            'To export a large price book, download one page at a time or filter by exact SKU.', $this->contents
        );
        self::assertArrayNotHasKey('Content-Disposition', $this->headers);
    }

    public function testUnexpectedAllDownloadErrorRemainsPrivateAndGeneric(): void
    {
        $this->validRequest();
        $this->body += ['scope' => 'all'];
        $this->book->method('download')->willThrowException(new \RuntimeException('PRIVATE SQL details'));
        $this->csv->expects(self::never())->method('render');
        $this->execute();
        self::assertSame(500, $this->status);
        self::assertStringNotContainsString('PRIVATE', $this->contents);
        self::assertArrayNotHasKey('Content-Disposition', $this->headers);
    }

    #[DataProvider('failures')]
    public function testExceptionResponsesArePrivateAndDoNotExposeDetails(\Throwable $exception, int $status): void
    {
        $this->validRequest();
        $this->book->method('page')->willThrowException($exception);
        $this->csv->expects(self::never())->method('render');
        $this->execute();
        self::assertSame($status, $this->status);
        self::assertStringNotContainsString('PRIVATE', $this->contents);
        self::assertArrayNotHasKey('Content-Disposition', $this->headers);
    }

    public static function failures(): array
    {
        return [[new LocalizedException(__('PRIVATE account 99')), 400], [new \RuntimeException('PRIVATE SQL details'), 500]];
    }

    private function validRequest(bool $loggedIn = true): void
    {
        $this->request->method('isPost')->willReturn(true);
        $this->body = ['form_key' => 'KEY'];
        $this->formKey->method('validate')->willReturn(true);
        $this->session->method('isLoggedIn')->willReturn($loggedIn);
        $this->session->method('getCustomerId')->willReturn($loggedIn ? 7 : null);
    }

    private function execute(): void
    {
        self::assertSame($this->result, $this->controller->execute());
        $this->assertPrivate();
    }

    private function assertPrivate(): void
    {
        self::assertSame('private, no-store, no-cache, must-revalidate', $this->headers['Cache-Control']);
        self::assertSame('no-cache', $this->headers['Pragma']);
        self::assertSame('0', $this->headers['Expires']);
        self::assertSame('nosniff', $this->headers['X-Content-Type-Options']);
    }
}
