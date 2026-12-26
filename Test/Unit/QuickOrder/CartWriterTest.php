<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\QuickOrder;

use KramKit\CustomerSpecificPricing\Model\Pricing\Eligibility;
use KramKit\CustomerSpecificPricing\Model\Pricing\QuoteTarget;
use KramKit\CustomerSpecificPricing\Model\QuickOrder\CartWriter;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Checkout\Model\Cart;
use Magento\Checkout\Model\Session;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\CartRepositoryInterfaceFactory;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Item;
use Magento\Quote\Model\Quote\Item\Option;
use Magento\Quote\Model\QuoteFactory;
use Magento\Store\Model\Store;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CartWriterTest extends TestCase
{
    private const CUSTOMER = 11;
    private const QUOTE = 17;
    private const PRODUCT = 5;
    private const AGREEMENT = 22;
    private const TARGETS = [
        self::PRODUCT => ['qty' => '0.875', 'quantity' => '2.125', 'price' => '12.3457', 'agreement_id' => self::AGREEMENT],
    ];
    private const PARENT = 90;
    private const VARIANT_TARGETS = [
        self::PRODUCT => [
            'qty' => '1', 'quantity' => '3', 'price' => '12.3457', 'agreement_id' => self::AGREEMENT,
            'parent_id' => self::PARENT, 'super_attribute' => [93 => 10, 94 => 20],
        ],
    ];
    private const VARIANT_REQUEST = [self::PARENT, ['qty' => 1.0, 'super_attribute' => [93 => 10, 94 => 20]]];
    private const CUSTOMER_LOCK = ['customer_entity', ['entity_id = ?' => self::CUSTOMER], null];
    private const SAVED_CART_LOCK = [
        'quote', ['entity_id = ?' => self::QUOTE, 'customer_id = ?' => self::CUSTOMER, 'is_active = ?' => 1], null,
    ];
    private const SHARED_SCOPE_LOCK = [
        'quote', ['customer_id = ?' => self::CUSTOMER, 'is_active = ?' => 1, 'store_id IN (?)' => [3, 4]], 1,
    ];

    #[DataProvider('quoteKinds')]
    public function testSuccessUsesIsolatedQuoteAndPublishesItAfterCommit(bool $saved): void
    {
        $valid = $this->item($saved ? [
            'base_tax_calculation_price' => 12.3457,
            'base_calculation_price' => 90.00,
        ] : []);
        $unrelated = $this->item(['product_id' => 99, 'custom_price' => 3.50]);
        $events = $this->runWrite($saved, [$valid, $unrelated]);

        self::assertSame([
            'begin', 'lock customer_entity', 'lock quote', 'verify', 'set working cart', 'add', 'clear address cache',
            'recollect shipping', 'collect totals', 'validate', 'save', 'validate', 'commit', 'publish working cart',
        ], $events);
    }

    public static function quoteKinds(): iterable
    {
        yield 'reload saved cart' => [true];
        yield 'create isolated unsaved cart' => [false];
    }

    #[DataProvider('unavailableQuotes')]
    public function testRejectsChangedOwnerOrActiveQuoteWithoutMutating(
        int $quoteId,
        array $lookups,
        ?array $sessionData,
        ?array $repositoryData,
        string $message
    ): void {
        $events = [];
        $db = $this->database($events, $lookups, false);
        $checkout = $this->createMock(Session::class);
        $checkout->expects($sessionData === null ? self::never() : self::once())->method('getQuote')
            ->willReturn($sessionData === null ? null : $this->quote($sessionData));
        $checkout->expects(self::never())->method('replaceQuote');
        $cart = $this->createMock(Cart::class);
        $cart->expects(self::never())->method('setQuote');
        $cart->expects(self::never())->method('addProduct');
        $cart->expects(self::never())->method('save');
        $writer = $this->writer(
            $db,
            $checkout,
            $cart,
            $repositoryData === null ? null : $this->quote($repositoryData),
            null
        );

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage($message);
        $writer->commit(self::CUSTOMER, $quoteId, static fn () => self::fail('An ineligible cart must never be reviewed.'));
    }

    public static function unavailableQuotes(): iterable
    {
        $customer = [self::CUSTOMER_LOCK, self::CUSTOMER];
        $activeQuote = [self::SAVED_CART_LOCK, self::QUOTE];
        $saved = [$customer, $activeQuote];
        yield 'customer missing' => [
            self::QUOTE, [[self::CUSTOMER_LOCK, false]], null, null, 'The customer account changed.',
        ];
        yield 'no active quote for this owner' => [
            self::QUOTE, [$customer, [self::SAVED_CART_LOCK, false]], null, null, 'Your cart is no longer active.',
        ];
        yield 'session quote ID changed' => [
            self::QUOTE, $saved, ['entity_id' => 19], null, 'Your cart changed.',
        ];
        yield 'session quote owner changed' => [
            self::QUOTE, $saved, ['customer_id' => 12], null, 'Your cart changed.',
        ];
        yield 'reloaded quote owner changed' => [
            self::QUOTE, $saved, [], ['customer_id' => 12], 'Your cart changed.',
        ];
        yield 'reloaded quote is guest' => [
            self::QUOTE, $saved, [], ['customer_is_guest' => true], 'Your cart changed.',
        ];
        yield 'another active cart within shared store scope' => [
            0, [$customer, [self::SHARED_SCOPE_LOCK, 19]], ['entity_id' => null], null,
            'Review your current cart before adding items.',
        ];
        yield 'unsaved cart contains items' => [
            0, [$customer, [self::SHARED_SCOPE_LOCK, false]], ['entity_id' => null, 'has_items' => true], null,
            'Review your current cart before adding items.',
        ];
    }

    public function testScopeRevalidationFailureRollsBackBeforeChangingTheCart(): void
    {
        $events = [];
        $db = $this->database($events, [
            [self::CUSTOMER_LOCK, self::CUSTOMER], [self::SAVED_CART_LOCK, self::QUOTE],
        ], false);
        $checkout = $this->createMock(Session::class);
        $checkout->expects(self::once())->method('getQuote')->willReturn($this->quote([
            'store' => $this->createStub(Store::class),
            'customer' => $this->createStub(CustomerInterface::class),
        ]));
        $checkout->expects(self::never())->method('replaceQuote');
        $cart = $this->createMock(Cart::class);
        $cart->expects(self::never())->method('setQuote');
        $cart->expects(self::never())->method('addProduct');
        $cart->expects(self::never())->method('save');
        $working = $this->quote([]);
        $working->method('setStore')->willReturnSelf();
        $working->method('setCustomer')->willReturnSelf();
        $working->method('setCustomerIsGuest')->willReturnSelf();
        $writer = $this->writer($db, $checkout, $cart, $working, null);
        $failure = new LocalizedException(__('This review belongs to another store.'));

        try {
            $writer->commit(self::CUSTOMER, self::QUOTE, static function (Quote $quote) use (
                &$events, $working, $failure
            ): never {
                self::assertSame($working, $quote);
                $events[] = 'verify scope';
                throw $failure;
            });
            self::fail('The cart writer must propagate the scope validation failure.');
        } catch (LocalizedException $exception) {
            self::assertSame($failure, $exception);
        }
        self::assertSame(['begin', 'lock customer_entity', 'lock quote', 'verify scope', 'rollback'], $events);
    }

    #[DataProvider('invalidItems')]
    public function testInvalidItemsRollBackBeforeSave(array $itemData, string $message): void
    {
        $items = array_map($this->item(...), $itemData);
        $failure = new LocalizedException(__($message));
        self::assertSame([
            'begin', 'lock customer_entity', 'lock quote', 'verify', 'set working cart', 'add', 'clear address cache',
            'recollect shipping', 'collect totals', 'validate', 'rollback', 'restore session', 'restore cart',
        ], $this->runWrite(true, $items, failure: $failure));
    }

    public static function invalidItems(): iterable
    {
        $error = 'An item no longer matches your quick order review.';
        yield 'missing item' => [[], 'Unable to add every reviewed item to your cart.'];
        yield 'split lines' => [[[], []], $error];
        yield 'changed agreement' => [[['kramkit_price_id' => 23]], $error];
        yield 'missing agreement' => [[['kramkit_price_id' => null]], $error];
        yield 'custom price' => [[['custom_price' => 12.3457]], $error];
        yield 'original custom price' => [[['original_custom_price' => 12.3457]], $error];
        yield 'wrong total quantity' => [[['qty' => '0.875']], $error];
        yield 'wrong tax calculation price' => [[['base_tax_calculation_price' => 12.3456]], $error];
        yield 'wrong fallback price' => [[['base_calculation_price' => 12.3456]], $error];
        yield 'Magento item error' => [[['has_error' => true]], $error];
    }

    public function testWritesTwoDistinctNativeSelectionsOfTheSameConfigurableProduct(): void
    {
        $items = [
            $this->configurableItem(),
            $this->configurableItem(childId: 6, parentData: ['qty' => '2', 'kramkit_price_id' => 27]),
        ];
        $targets = self::VARIANT_TARGETS + [
            6 => [
                'qty' => '2', 'quantity' => '2', 'price' => '12.3457', 'agreement_id' => 27,
                'parent_id' => self::PARENT, 'super_attribute' => [93 => 12, 94 => 20],
            ],
        ];

        self::assertSame([
            'begin', 'lock customer_entity', 'lock quote', 'verify', 'set working cart', 'add', 'add',
            'clear address cache', 'recollect shipping', 'collect totals', 'validate', 'save', 'validate',
            'commit', 'publish working cart',
        ], $this->runWrite(
            true,
            $items,
            targets: $targets,
            requests: [self::VARIANT_REQUEST, [self::PARENT, ['qty' => 2.0, 'super_attribute' => [93 => 12, 94 => 20]]]]
        ));
    }

    #[DataProvider('invalidVariantLines')]
    public function testVariantWriteRollsBackWhenTheExpectedSelectionIsAbsentOrAmbiguous(
        array $lines,
        string $message
    ): void {
        $items = array_map(fn (array $data): Item => $this->configurableItem(...$data), $lines);
        self::assertSame([
            'begin', 'lock customer_entity', 'lock quote', 'verify', 'set working cart', 'add', 'clear address cache',
            'recollect shipping', 'collect totals', 'validate', 'rollback', 'restore session', 'restore cart',
        ], $this->runWrite(
            true,
            $items,
            failure: new LocalizedException(__($message)),
            targets: self::VARIANT_TARGETS,
            requests: [self::VARIANT_REQUEST]
        ));
    }

    public static function invalidVariantLines(): iterable
    {
        $missing = 'Unable to add every reviewed item to your cart.';
        $mismatch = 'An item no longer matches your quick order review.';
        yield 'different selected child' => [[['childId' => 6]], $missing];
        yield 'native option contradicts the child' => [[['selectedId' => 6]], $missing];
        yield 'child carries a custom price' => [[['childData' => ['original_custom_price' => 0]]], $missing];
        yield 'parent carries a custom price' => [[['parentData' => ['custom_price' => 12.3457]]], $missing];
        yield 'valid and repriced duplicate' => [[[], ['parentData' => ['custom_price' => 0]]], $missing];
        yield 'valid and contradictory duplicate' => [[[], ['selectedId' => 6]], $missing];
        yield 'same variant appears on split lines' => [[[], []], $mismatch];
    }

    public function testLateSaveExceptionRollsBackAndRestoresTheOriginalQuote(): void
    {
        $exception = new \RuntimeException('An observer failed after save.');
        self::assertSame([
            'begin', 'lock customer_entity', 'lock quote', 'verify', 'set working cart', 'add', 'clear address cache',
            'recollect shipping', 'collect totals', 'validate', 'save', 'rollback', 'restore session', 'restore cart',
        ], $this->runWrite(false, [$this->item()], failure: $exception, saveFailure: $exception));
    }

    public function testSaveThatChangesTheAgreementIsRolledBackAfterRevalidation(): void
    {
        $failure = new LocalizedException(__('An item no longer matches your quick order review.'));
        self::assertSame([
            'begin', 'lock customer_entity', 'lock quote', 'verify', 'set working cart', 'add', 'clear address cache',
            'recollect shipping', 'collect totals', 'validate', 'save', 'validate', 'rollback',
            'restore session', 'restore cart',
        ], $this->runWrite(true, [$this->item()], [$this->item(['kramkit_price_id' => 23])], $failure));
    }

    private function runWrite(
        bool $saved,
        array $items,
        ?array $savedItems = null,
        ?\Throwable $failure = null,
        ?\Throwable $saveFailure = null,
        array $targets = self::TARGETS,
        array $requests = [[self::PRODUCT, ['qty' => 0.875]]]
    ): array {
        $events = [];
        $successful = $failure === null;
        $shouldSave = $successful || $saveFailure !== null || $savedItems !== null;
        $quoteId = $saved ? self::QUOTE : 0;
        $store = $this->createStub(Store::class);
        $customer = $this->createStub(CustomerInterface::class);
        $original = $this->quote(['entity_id' => $quoteId, 'store' => $store, 'customer' => $customer]);
        $working = $this->createPartialMock(Quote::class, [
            'getCustomerIsGuest', 'setIsActive', 'setStore', 'setCustomer', 'setCustomerIsGuest',
            'collectTotals', 'getAllAddresses', 'getShippingAddress', 'getAllVisibleItems', 'getStoreId',
        ]);
        $working->setData(['customer_id' => self::CUSTOMER, 'totals_collected_flag' => true]);
        $working->method('getCustomerIsGuest')->willReturn(false);
        $working->method('getStoreId')->willReturn(3);
        $working->expects(self::exactly($saved ? 0 : 1))->method('setIsActive')->with(true)->willReturnSelf();
        $working->expects(self::once())->method('setStore')->with(self::identicalTo($store))->willReturnSelf();
        $working->expects(self::once())->method('setCustomer')->with(self::identicalTo($customer))->willReturnSelf();
        $working->expects(self::once())->method('setCustomerIsGuest')->with(false)->willReturnSelf();
        $working->expects(self::once())->method('collectTotals')->willReturnCallback(
            static function () use (&$events, $working): Quote {
                self::assertFalse($working->getData('totals_collected_flag'));
                $events[] = 'collect totals';
                return $working;
            }
        );
        $address = $this->createMock(Address::class);
        $address->expects(self::once())->method('unsetData')->with('cached_items_all')->willReturnCallback(
            static function () use (&$events, $address): Address {
                $events[] = 'clear address cache';
                return $address;
            }
        );
        $address->expects(self::once())->method('__call')->with('setCollectShippingRates', [true])->willReturnCallback(
            static function () use (&$events, $address): Address {
                $events[] = 'recollect shipping';
                return $address;
            }
        );
        $working->method('getAllAddresses')->willReturn([$address]);
        $working->method('getShippingAddress')->willReturn($address);
        $working->expects(self::exactly($shouldSave && $saveFailure === null ? 2 : 1))->method('getAllVisibleItems')
            ->willReturnCallback(static function () use (&$events, $items, $savedItems): array {
                $events[] = 'validate';
                return in_array('save', $events, true) ? ($savedItems ?? $items) : $items;
            });
        $checkout = $this->createMock(Session::class);
        $checkout->expects(self::once())->method('getQuote')->willReturn($original);
        $checkout->expects(self::once())->method('replaceQuote')->with(self::identicalTo($successful ? $working : $original))
            ->willReturnCallback(static function () use (&$events, $successful, $checkout): Session {
                $events[] = $successful ? 'publish working cart' : 'restore session';
                return $checkout;
            });
        $cart = $this->createMock(Cart::class);
        $cart->expects(self::exactly($successful ? 1 : 2))->method('setQuote')
            ->willReturnCallback(static function (Quote $quote) use (&$events, $working, $original, $cart): Cart {
                $restoring = in_array('rollback', $events, true);
                self::assertSame($restoring ? $original : $working, $quote);
                $events[] = $restoring ? 'restore cart' : 'set working cart';
                return $cart;
            });
        $parents = [];
        foreach ($requests as [$id, $request]) {
            if (isset($request['super_attribute'])) {
                $parents[] = [$id, $this->createStub(Product::class)];
            }
        }
        $products = $this->createMock(ProductRepositoryInterface::class);
        $products->expects(self::exactly(count($parents)))->method('getById')
            ->willReturnCallback(static function ($id, $editMode, $storeId, $forceReload) use (&$parents): Product {
                [$parentId, $product] = array_shift($parents);
                self::assertSame([$parentId, false, 3, true], [$id, $editMode, $storeId, $forceReload]);
                return $product;
            });
        $selectedParentProducts = array_column($parents, 1);
        $cart->expects(self::exactly(count($requests)))->method('addProduct')
            ->willReturnCallback(static function ($product, $request) use (
                &$events, &$requests, &$selectedParentProducts, $cart
            ): Cart {
                [$id, $expectedRequest] = array_shift($requests);
                self::assertSame(
                    isset($expectedRequest['super_attribute']) ? array_shift($selectedParentProducts) : $id,
                    $product
                );
                self::assertSame($expectedRequest, $request);
                $events[] = 'add';
                return $cart;
            });
        $cart->expects($shouldSave ? self::once() : self::never())->method('save')->willReturnCallback(
            static function () use (&$events, $cart, $saveFailure): Cart {
                $events[] = 'save';
                if ($saveFailure) {
                    throw $saveFailure;
                }
                return $cart;
            }
        );
        $db = $this->database($events, [
            [self::CUSTOMER_LOCK, self::CUSTOMER],
            $saved ? [self::SAVED_CART_LOCK, $quoteId] : [self::SHARED_SCOPE_LOCK, false],
        ], $successful);
        $writer = $this->writer($db, $checkout, $cart, $saved ? $working : null, $saved ? null : $working, $products);
        try {
            $writer->commit(self::CUSTOMER, $quoteId, static function (Quote $quote) use (
                &$events, $working, $targets
            ): array {
                self::assertSame($working, $quote);
                $events[] = 'verify';
                return $targets;
            });
            self::assertNull($failure, 'The invalid cart write must throw.');
        } catch (LocalizedException $exception) {
            self::assertInstanceOf(LocalizedException::class, $failure);
            self::assertSame($failure->getMessage(), $exception->getMessage());
        } catch (\RuntimeException $exception) {
            self::assertSame($failure, $exception, 'The original save failure must be rethrown.');
        }
        return $events;
    }

    private function database(array &$events, array $lookups, bool $successful): AdapterInterface
    {
        $answers = [];
        $selects = [];
        foreach ($lookups as [[$table, $conditions, $limit], $result]) {
            $select = $this->createMock(Select::class);
            $select->expects(self::once())->method('from')->with('prefix_' . $table, 'entity_id')->willReturnSelf();
            $select->expects(self::exactly(count($conditions)))->method('where')->willReturnCallback(
                static function (string $condition, mixed $value) use (&$conditions, $select): Select {
                    self::assertArrayHasKey($condition, $conditions);
                    self::assertSame($conditions[$condition], $value);
                    unset($conditions[$condition]);
                    return $select;
                }
            );
            $select->expects($limit === null ? self::never() : self::once())->method('limit')
                ->with($limit)->willReturnSelf();
            $select->expects(self::once())->method('forUpdate')->with(true)->willReturnSelf();
            $answers[spl_object_id($select)] = [$table, $result];
            $selects[] = $select;
            unset($conditions);
        }
        $adapter = $this->createMock(AdapterInterface::class);
        $adapter->expects(self::exactly(count($selects)))->method('select')->willReturnOnConsecutiveCalls(...$selects);
        $adapter->expects(self::exactly(count($selects)))->method('fetchOne')->willReturnCallback(
            static function (Select $select) use (&$events, &$answers): mixed {
                $id = spl_object_id($select);
                self::assertArrayHasKey($id, $answers);
                [$table, $result] = $answers[$id];
                unset($answers[$id]);
                $events[] = 'lock ' . $table;
                return $result;
            }
        );
        $adapter->expects(self::once())->method('beginTransaction')->willReturnCallback(
            static function () use (&$events): void { $events[] = 'begin'; }
        );
        $adapter->expects($successful ? self::once() : self::never())->method('commit')->willReturnCallback(
            static function () use (&$events): void { $events[] = 'commit'; }
        );
        $adapter->expects($successful ? self::never() : self::once())->method('rollBack')->willReturnCallback(
            static function () use (&$events): void { $events[] = 'rollback'; }
        );
        return $adapter;
    }

    private function writer(
        AdapterInterface $db,
        Session $checkout,
        Cart $cart,
        ?Quote $reloaded,
        ?Quote $created,
        ?ProductRepositoryInterface $products = null
    ): CartWriter {
        $resources = $this->createStub(ResourceConnection::class);
        $resources->method('getConnection')->willReturn($db);
        $resources->method('getTableName')->willReturnCallback(static fn (string $table): string => 'prefix_' . $table);
        $repository = $this->createMock(CartRepositoryInterface::class);
        $repository->expects($reloaded === null ? self::never() : self::once())->method('getActive')
            ->with(self::QUOTE)->willReturn($reloaded);
        $repositories = $this->createMock(CartRepositoryInterfaceFactory::class);
        $repositories->expects($reloaded === null ? self::never() : self::once())->method('create')->willReturn($repository);
        $quotes = $this->createMock(QuoteFactory::class);
        $quotes->expects($created === null ? self::never() : self::once())->method('create')->willReturn($created);
        return new CartWriter(
            $resources, $checkout, $cart, $repositories, $quotes, new QuoteTarget(new Eligibility()),
            $products ?? $this->createStub(ProductRepositoryInterface::class)
        );
    }

    private function quote(array $data): Quote
    {
        $quote = $this->createStub(Quote::class);
        $data += ['entity_id' => self::QUOTE];
        $quote->method('getId')->willReturn($data['entity_id']);
        $quote->method('__call')->willReturnCallback(static fn ($method) => $method === 'getCustomerId'
            ? ($data['customer_id'] ?? self::CUSTOMER) : null);
        $quote->method('getCustomerIsGuest')->willReturn($data['customer_is_guest'] ?? false);
        $quote->method('getSharedStoreIds')->willReturn([3, 4]);
        $quote->method('getAllItems')->willReturn(($data['has_items'] ?? false) ? [$this->item()] : []);
        $quote->method('getStore')->willReturn($data['store'] ?? null);
        $quote->method('getCustomer')->willReturn($data['customer'] ?? null);
        return $quote;
    }

    private function item(array $data = []): Item
    {
        $item = $this->getStubBuilder(Item::class)->onlyMethods([])->disableOriginalConstructor()->getStub();
        $item->setData($data + [
            'product_id' => self::PRODUCT,
            'qty' => '2.125',
            'base_calculation_price' => 12.3457,
            'kramkit_price_id' => self::AGREEMENT,
        ]);
        return $item;
    }

    private function configurableItem(
        int $childId = self::PRODUCT,
        ?int $selectedId = null,
        array $childData = [],
        array $parentData = []
    ): Item {
        $variant = (new \ReflectionClass(Product::class))->newInstanceWithoutConstructor();
        $variant->setData(['entity_id' => $childId, 'type_id' => 'simple']);
        $configurable = (new \ReflectionClass(Product::class))->newInstanceWithoutConstructor();
        $configurable->setData(['entity_id' => self::PARENT, 'type_id' => 'configurable']);
        $parent = $this->item($parentData + ['product_id' => self::PARENT, 'product' => $configurable, 'qty' => '3']);
        $this->item($childData + ['product_id' => $childId, 'product' => $variant, 'qty' => '1'])->setParentItem($parent);
        $selection = (new \ReflectionClass(Option::class))->newInstanceWithoutConstructor();
        return $parent->addOption(
            $selection->setData(['code' => 'simple_product', 'value' => (string)($selectedId ?? $childId)])
        );
    }
}
