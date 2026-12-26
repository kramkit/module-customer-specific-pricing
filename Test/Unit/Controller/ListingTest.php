<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Controller;

use KramKit\CustomerSpecificPricing\Controller\Price\Listing;
use KramKit\CustomerSpecificPricing\Model\Pricing\ProductPrice;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Exception\NoSuchEntityException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class ListingTest extends TestCase
{
    private RequestInterface $request;
    private Validator $formKey;
    private Json $result;
    private ProductPrice $pricing;
    private Listing $controller;

    protected function setUp(): void
    {
        $this->request = $this->createMock(RequestInterface::class);
        $this->formKey = $this->createMock(Validator::class);
        $this->result = $this->createMock(Json::class);
        $factory = $this->createMock(JsonFactory::class);
        $factory->method('create')->willReturn($this->result);
        $this->pricing = $this->createMock(ProductPrice::class);
        $this->controller = new Listing($this->request, $this->formKey, $factory, $this->pricing);
        $this->result->expects(self::exactly(2))->method('setHeader')->willReturnCallback(
            function ($name, $value, $replace) {
                self::assertTrue($replace);
                self::assertSame([
                    'Cache-Control' => 'private, no-store, no-cache, must-revalidate',
                    'Pragma' => 'no-cache',
                ][$name], $value);
                return $this->result;
            }
        );
        $this->result->method('setData')->willReturnSelf();
    }

    #[DataProvider('invalidRequests')]
    public function testRejectsInvalidRequests(mixed $input, bool $validKey): void
    {
        $this->request->method('getParam')->with('products')->willReturn($input);
        $this->formKey->method('validate')->with($this->request)->willReturn($validKey);
        $this->pricing->expects(self::never())->method('listing');
        $this->result->expects(self::once())->method('setData')->with(
            self::callback(static fn ($data) => isset($data['messages'])
                && $data['messages'] instanceof \stdClass && !(array)$data['messages'])
        );
        self::assertSame($this->result, $this->controller->execute());
    }

    public static function invalidRequests(): array
    {
        return [
            'invalid form key' => ['1,2', false],
            'missing input' => [null, true],
            'array input' => [['1', '2'], true],
            'empty input' => ['', true],
            'zero ID' => ['0,1', true],
            'negative ID' => ['-1', true],
            'leading zero' => ['01', true],
            'duplicate ID' => ['1,2,1', true],
            'whitespace' => ['1, 2', true],
            'trailing comma' => ['1,', true],
            'oversized ID' => ['12345678901', true],
            'too many IDs' => [implode(',', range(1, 51)), true],
        ];
    }

    public function testReturnsPricesForValidRequestWithoutCaching(): void
    {
        $this->request->method('getParam')->with('products')->willReturn('12,34');
        $this->formKey->method('validate')->willReturn(true);
        $this->pricing->expects(self::once())->method('listing')->with([12, 34])->willReturn([12 => 'Price']);
        $this->result->expects(self::once())->method('setData')->with(
            self::callback(static fn ($data) => (array)$data['messages'] === [12 => 'Price'])
        );
        self::assertSame($this->result, $this->controller->execute());
    }

    public function testSuppressesStaleResultsWhenAnEntityWasDeleted(): void
    {
        $this->request->method('getParam')->with('products')->willReturn('12');
        $this->formKey->method('validate')->willReturn(true);
        $this->pricing->expects(self::once())->method('listing')->with([12])
            ->willThrowException(new NoSuchEntityException());
        $this->result->expects(self::once())->method('setData')->with(
            self::callback(static fn ($data) => $data['messages'] instanceof \stdClass && !(array)$data['messages'])
        );
        self::assertSame($this->result, $this->controller->execute());
    }
}
