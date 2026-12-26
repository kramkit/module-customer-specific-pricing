<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\PriceBook;

use KramKit\CustomerSpecificPricing\Model\PriceBook\Book;
use KramKit\CustomerSpecificPricing\Model\PriceBook\Variants;
use KramKit\CustomerSpecificPricing\Model\Resolver\CustomerPriceBook;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\GraphQl\Model\Query\ContextInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class CustomerPriceBookTest extends TestCase
{
    private Book $book;
    private Variants $variants;
    private CustomerPriceBook $resolver;

    protected function setUp(): void
    {
        $this->book = $this->createMock(Book::class);
        $this->variants = $this->createMock(Variants::class);
        $this->resolver = new CustomerPriceBook($this->book, $this->variants);
    }

    #[DataProvider('unauthorizedContexts')]
    public function testOnlyAuthenticatedCustomersCanReadTheBook(?int $type, ?int $id, bool $missing): void
    {
        $this->book->expects(self::never())->method('page');
        $this->variants->expects(self::never())->method('page');
        $this->expectException(GraphQlAuthorizationException::class);
        $this->resolve(['parent_sku' => 'PARENT'], $missing ? null : $this->context($type, $id));
    }

    public static function unauthorizedContexts(): array
    {
        return [
            [null, null, true], [UserContextInterface::USER_TYPE_GUEST, 0, false],
            [UserContextInterface::USER_TYPE_ADMIN, 1, false],
            [UserContextInterface::USER_TYPE_INTEGRATION, 1, false],
            [UserContextInterface::USER_TYPE_CUSTOMER, 0, false],
        ];
    }

    #[DataProvider('invalidInputs')]
    public function testRejectsMalformedInputBeforeCallingBook(array $args): void
    {
        $this->book->expects(self::never())->method('page');
        $this->variants->expects(self::never())->method('page');
        $this->expectException(GraphQlInputException::class);
        $this->resolve($args);
    }

    public static function invalidInputs(): array
    {
        return [
            [['quantity' => ['1']]], [['quantity' => 1.0]], [['sku' => ['A']]], [['after' => []]],
            [['parent_sku' => ['PARENT']]], [['parent_sku' => 5]],
            [['after' => '-1']], [['after' => '01']], [['after' => '4294967296']], [['after' => '1e2']],
            [['page_size' => '20']], [['page_size' => 0]], [['page_size' => 21]],
        ];
    }

    public function testUsesTokenCustomerAndStrictlyProjectsSafePageFields(): void
    {
        $this->variants->expects(self::never())->method('page');
        $this->book->expects(self::once())->method('page')->with(7, '1.0001', 'Ä', 4294967295, 2)
            ->willReturn([
                'items' => [[
                    'product' => new \stdClass(), 'product_id' => 1, 'customer_id' => 99,
                    'agreement_id' => 4, 'reference' => 'PRIVATE',
                    'sku' => 'Ä', 'name' => 'Café', 'quantity' => '1.0001', 'unit_price' => null,
                    'breaks' => [['quantity' => '10.0001', 'unit_price' => 4.5, 'agreement_id' => 5]],
                    'variant_options' => [['label' => 'PRIVATE', 'value' => 'PRIVATE', 'reference' => 'PRIVATE']],
                    'ends_at' => null,
                ]],
                'quantity' => '1.0001', 'currency' => 'EUR', 'includes_tax' => false,
                'next_after' => 4294967295, 'customer_email' => 'PRIVATE',
            ]);
        self::assertSame([
            'items' => [[
                'sku' => 'Ä', 'name' => 'Café', 'quantity' => '1.0001', 'unit_price' => null,
                'breaks' => [['quantity' => '10.0001', 'unit_price' => 4.5]], 'ends_at' => null, 'variant_options' => [],
            ]],
            'quantity' => '1.0001', 'currency' => 'EUR', 'includes_tax' => false, 'next_after' => '4294967295',
        ], $this->resolve(['quantity' => '1.0001', 'sku' => 'Ä', 'after' => '4294967295', 'page_size' => 2, 'customer_id' => 99]));
    }

    public function testDefaultsAndEndCursor(): void
    {
        $page = ['items' => [], 'quantity' => '1', 'currency' => 'USD', 'includes_tax' => true, 'next_after' => null];
        $this->book->expects(self::once())->method('page')->with(7, '1', '', 0, 20)->willReturn($page);
        $this->variants->expects(self::never())->method('page');
        self::assertSame($page, $this->resolve(['parent_sku' => '']));
    }

    public function testParentScopeUsesTokenAndProjectsOnlyPublicVariantOptionFields(): void
    {
        $this->book->expects(self::never())->method('page');
        $this->variants->expects(self::once())->method('page')->with(7, ' Parent-Ä ', '2.125', 19, 'Child-É', 1)
            ->willReturn([
                'items' => [[
                    'product' => new \stdClass(), 'parent_id' => 21, 'customer_id' => 99, 'agreement_id' => 4,
                    'sku' => 'Child-É', 'name' => 'Manteau', 'quantity' => '2.125', 'unit_price' => 4.5,
                    'breaks' => [], 'ends_at' => '2026-12-31 12:00:00',
                    'variant_options' => [
                        ['label' => 'Couleur', 'value' => 'Bleu', 'attribute_id' => 98, 'reference' => 'PRIVATE'],
                        ['label' => 'Taille', 'value' => 'Petit', 'option_id' => 8],
                    ],
                ]],
                'quantity' => '2.125', 'currency' => 'EUR', 'includes_tax' => true,
                'next_after' => 37, 'customer_email' => 'PRIVATE',
            ]);

        self::assertSame([
            'items' => [[
                'sku' => 'Child-É', 'name' => 'Manteau', 'quantity' => '2.125', 'unit_price' => 4.5,
                'breaks' => [], 'ends_at' => '2026-12-31 12:00:00',
                'variant_options' => [['label' => 'Couleur', 'value' => 'Bleu'], ['label' => 'Taille', 'value' => 'Petit']],
            ]],
            'quantity' => '2.125', 'currency' => 'EUR', 'includes_tax' => true, 'next_after' => '37',
        ], $this->resolve([
            'parent_sku' => ' Parent-Ä ', 'sku' => 'Child-É', 'quantity' => '2.125', 'after' => '19', 'page_size' => 1,
            'customer_id' => 99, 'website_id' => 2,
        ]));
    }

    public function testEmptyVariantResultNeverFallsBackToStandaloneBook(): void
    {
        $page = ['items' => [], 'quantity' => '1', 'currency' => 'USD', 'includes_tax' => true, 'next_after' => null];
        $this->book->expects(self::never())->method('page');
        $this->variants->expects(self::once())->method('page')->with(7, 'Unavailable', '1', 0, '', 20)->willReturn($page);
        self::assertSame($page, $this->resolve(['parent_sku' => 'Unavailable']));
    }

    #[DataProvider('failures')]
    public function testDoesNotExposePricingExceptions(\Throwable $exception, bool $variants): void
    {
        $source = $variants ? $this->variants : $this->book;
        $other = $variants ? $this->book : $this->variants;
        $source->expects(self::once())->method('page')->willThrowException($exception);
        $other->expects(self::never())->method('page');
        $this->expectException(GraphQlInputException::class);
        $this->expectExceptionMessage('Your prices are unavailable for these options.');
        $this->resolve($variants ? ['parent_sku' => 'PARENT'] : []);
    }

    public static function failures(): array
    {
        return [
            [new LocalizedException(__('PRIVATE customer 99')), false], [new \RuntimeException('PRIVATE database'), false],
            [new LocalizedException(__('PRIVATE customer 99')), true], [new \RuntimeException('PRIVATE database'), true],
        ];
    }

    public function testSchemaMarksIndependentQueryNonCacheableAndOmitsBuyerArguments(): void
    {
        $schema = file_get_contents(dirname(__DIR__, 3) . '/etc/schema.graphqls');
        self::assertMatchesRegularExpression('/customerPriceBook\([^\n]+\)\s*:\s*KramKitCustomerPriceBook!\s*@resolver\([^\n]+\)\s*@cache\(cacheable: false\)/', $schema);
        preg_match('/customerPriceBook\(([^\n]+)\)/', $schema, $matches);
        self::assertStringNotContainsString('customer', $matches[1]);
        self::assertStringContainsString('after: ID', $matches[1]);
        self::assertStringContainsString('parent_sku: String', $matches[1]);
        self::assertMatchesRegularExpression('/variant_options:\s*\[[\w]+!\]!/', $schema);
    }

    private function context(?int $type = UserContextInterface::USER_TYPE_CUSTOMER, ?int $id = 7): ContextInterface
    {
        $context = $this->createMock(ContextInterface::class);
        $context->method('getUserType')->willReturn($type);
        $context->method('getUserId')->willReturn($id);
        return $context;
    }

    private function resolve(array $args, mixed $context = false): array
    {
        return $this->resolver->resolve(
            $this->createMock(Field::class), $context === false ? $this->context() : $context,
            $this->createMock(ResolveInfo::class), null, $args
        );
    }
}
