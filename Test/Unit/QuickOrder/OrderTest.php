<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\QuickOrder;

use KramKit\CustomerSpecificPricing\Model\Config;
use KramKit\CustomerSpecificPricing\Model\QuickOrder\CartWriter;
use KramKit\CustomerSpecificPricing\Model\QuickOrder\Order;
use KramKit\CustomerSpecificPricing\Model\QuickOrder\Preview;
use KramKit\CustomerSpecificPricing\Model\QuickOrder\Retry;
use Magento\Checkout\Model\Session as Checkout;
use Magento\Customer\Model\Session;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OrderTest extends TestCase
{
    private const KEY = 'kramkit_quick_order_review';
    private const LINES = [['line' => 1, 'sku' => 'A', 'qty' => '2']];
    private const TARGETS = [5 => ['qty' => '2', 'quantity' => '3', 'price' => '10.0000', 'agreement_id' => 21]];

    #[DataProvider('unavailableAccounts')]
    public function testDisabledOrUnauthenticatedScopeRejectsBothOperations(array $settings, int $buyer): void
    {
        [$order, $state] = $this->order();
        foreach ($settings as $key => $value) {
            $state->$key = $value;
        }
        foreach ([
            static fn () => $order->review($buyer, self::LINES),
            static fn () => $order->confirm($buyer, 'token'),
        ] as $operation) {
            try {
                $operation();
                self::fail('Expected an unavailable account.');
            } catch (LocalizedException $exception) {
                self::assertStringContainsString('unavailable', $exception->getMessage());
            }
        }
        self::assertSame([], $state->builds);
        self::assertSame([], $state->commits);
        self::assertNull($state->draft);
        self::assertSame(0, $state->quoteReads);
    }

    public static function unavailableAccounts(): iterable
    {
        yield 'disabled' => [['enabled' => false], 11];
        yield 'guest' => [['loggedIn' => false], 11];
        yield 'no buyer' => [[], 0];
        yield 'different buyer' => [['customer' => 12], 11];
    }

    public function testReviewIsSessionScopedAndConfirmationRevalidatesFreshQuoteOnce(): void
    {
        [$order, $state, $quote, $fresh] = $this->order();
        $review = $order->review(11, self::LINES);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $review['token']);
        self::assertSame($state->result['review'], $review['review']);
        self::assertSame(11, $state->draft['buyer']);
        self::assertSame(3, $state->draft['store']);
        self::assertSame(17, $state->draft['quote']);
        self::assertSame(self::LINES, $state->draft['lines']);
        self::assertGreaterThan(time(), $state->draft['expires']);
        self::assertSame([[11, $quote, self::LINES]], $state->builds);

        $order->confirm(11, $review['token']);
        self::assertNull($state->draft);
        self::assertSame([[11, 17]], $state->commits);
        self::assertSame([self::TARGETS], $state->written);
        self::assertSame([[11, $quote, self::LINES], [11, $fresh, self::LINES]], $state->builds);
        $this->assertRejected(static fn () => $order->confirm(11, $review['token']), 'Review your quick order again');
        self::assertCount(1, $state->commits);
    }

    public function testWrongTokenBuyerAndStoreCannotConsumeAnotherReview(): void
    {
        [$order, $state] = $this->order();
        $token = $order->review(11, self::LINES)['token'];
        $this->assertRejected(static fn () => $order->confirm(11, str_repeat('0', 64)), 'Review your quick order again');
        self::assertSame($token, $state->draft['token']);
        $state->customer = 12;
        $this->assertRejected(static fn () => $order->confirm(12, $token), 'Review your quick order again');
        self::assertSame($token, $state->draft['token']);
        $state->customer = 11;
        $state->store = 4;
        $this->assertRejected(static fn () => $order->confirm(11, $token), 'Review your quick order again');
        self::assertSame($token, $state->draft['token']);
        self::assertSame([], $state->commits);
        $state->store = 3;
        $order->confirm(11, $token);
        self::assertSame([self::TARGETS], $state->written);
    }

    public function testLatestReviewWinsAndEmptyTargetsClearPreviousReview(): void
    {
        [$order, $state] = $this->order();
        $first = $order->review(11, self::LINES)['token'];
        $second = $order->review(11, self::LINES)['token'];
        self::assertNotSame($first, $second);
        $this->assertRejected(static fn () => $order->confirm(11, $first), 'Review your quick order again');
        self::assertSame($second, $state->draft['token']);
        $state->result['targets'] = [];
        $invalid = $order->review(11, self::LINES);
        self::assertSame('', $invalid['token']);
        self::assertSame($state->result['review'], $invalid['review']);
        self::assertNull($state->draft);
        $this->assertRejected(static fn () => $order->confirm(11, $second), 'Review your quick order again');
        self::assertSame([], $state->commits);
    }

    public function testExpiredReviewIsConsumedWithoutWriting(): void
    {
        [$order, $state] = $this->order();
        $token = $order->review(11, self::LINES)['token'];
        $state->draft['expires'] = time() - 1;
        $this->assertRejected(static fn () => $order->confirm(11, $token), 'expired');
        self::assertNull($state->draft);
        self::assertSame([], $state->commits);
        $this->assertRejected(static fn () => $order->confirm(11, $token), 'Review your quick order again');
    }

    #[DataProvider('changedResults')]
    public function testChangedCartOrOfferRejectsRevalidationWithoutWriting(array $result): void
    {
        [$order, $state, $quote, $fresh] = $this->order();
        $token = $order->review(11, self::LINES)['token'];
        $state->result = $result;
        $this->assertRejected(static fn () => $order->confirm(11, $token), 'cart or offer has changed');
        self::assertNull($state->draft);
        self::assertSame([[11, 17]], $state->commits);
        self::assertSame([], $state->written);
        self::assertSame([[11, $quote, self::LINES], [11, $fresh, self::LINES]], $state->builds);
    }

    public static function changedResults(): iterable
    {
        $base = self::previewResult();
        $cart = $base;
        $cart['cart'] = [18, [], '', 'EUR'];
        yield 'cart changed' => [$cart];
        $price = $base;
        $price['targets'][5]['price'] = '11.0000';
        yield 'price changed' => [$price];
        $buyerOffer = $base;
        $buyerOffer['targets'][5]['agreement_id'] = 22;
        yield 'winning agreement changed' => [$buyerOffer];
        $unavailable = $base;
        $unavailable['targets'] = [];
        yield 'no eligible targets' => [$unavailable];
        $review = $base;
        $review['review']['total'] = '99.0000';
        yield 'review changed' => [$review];
    }

    public function testWriterFailurePropagatesAndTokenCannotBeRetried(): void
    {
        [$order, $state] = $this->order();
        $token = $order->review(11, self::LINES)['token'];
        $state->writerFailure = new \RuntimeException('Write failed');
        try {
            $order->confirm(11, $token);
            self::fail('Expected the writer failure.');
        } catch (\RuntimeException $exception) {
            self::assertSame($state->writerFailure, $exception);
            self::assertSame([11, 3, self::LINES], $state->restored);
        }
        self::assertNull($state->draft);
        self::assertSame([], $state->written);
        $this->assertRejected(static fn () => $order->confirm(11, $token), 'Review your quick order again');
        self::assertCount(1, $state->commits);
    }

    private static function previewResult(): array
    {
        return [
            'review' => ['items' => [['sku' => 'A']], 'total' => '30.0000'],
            'targets' => self::TARGETS,
            'cart' => [17, [31 => [5, '1', null, null]], '', 'EUR'],
        ];
    }

    private function assertRejected(callable $operation, string $message): void
    {
        try {
            $operation();
            self::fail('Expected a localized rejection.');
        } catch (LocalizedException $exception) {
            self::assertStringContainsString($message, $exception->getMessage());
        }
    }

    private function order(): array
    {
        $state = (object)[
            'enabled' => true, 'loggedIn' => true, 'customer' => 11, 'store' => 3,
            'draft' => null, 'result' => self::previewResult(), 'builds' => [], 'commits' => [],
            'written' => [], 'quoteReads' => 0, 'writerFailure' => null,
        ];
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturnCallback(static fn () => $state->store);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $config = $this->createStub(Config::class);
        $config->method('isQuickOrderEnabled')->willReturnCallback(
            static fn ($id) => $state->enabled && $id === $state->store
        );
        $session = $this->createStub(Session::class);
        $session->method('isLoggedIn')->willReturnCallback(static fn () => $state->loggedIn);
        $session->method('getCustomerId')->willReturnCallback(static fn () => $state->customer);
        $session->method('getData')->willReturnCallback(static function ($key) use ($state) {
            self::assertSame(self::KEY, $key);
            return $state->draft;
        });
        $session->method('__call')->willReturnCallback(static function ($method, $args) use ($state, $session) {
            self::assertSame(self::KEY, $args[0]);
            if ($method === 'setData') {
                $state->draft = $args[1];
            } elseif ($method === 'unsetData') {
                $state->draft = null;
            } else {
                throw new \LogicException('Unexpected session method ' . $method);
            }
            return $session;
        });

        $quote = $this->createStub(Quote::class);
        $quote->method('getId')->willReturn(17);
        $fresh = $this->createStub(Quote::class);
        $fresh->method('getId')->willReturn(17);
        $checkout = $this->createStub(Checkout::class);
        $checkout->method('getQuote')->willReturnCallback(static function () use ($state, $quote): Quote {
            $state->quoteReads++;
            return $quote;
        });
        $preview = $this->createStub(Preview::class);
        $preview->method('build')->willReturnCallback(static function ($buyer, $quote, $lines) use ($state): array {
            $state->builds[] = [$buyer, $quote, $lines];
            return $state->result;
        });
        $writer = $this->createStub(CartWriter::class);
        $writer->method('commit')->willReturnCallback(static function ($buyer, $quoteId, $verify) use ($state, $fresh): void {
            $state->commits[] = [$buyer, $quoteId];
            if ($state->writerFailure) {
                throw $state->writerFailure;
            }
            $state->written[] = $verify($fresh);
        });
        $retry = $this->createStub(Retry::class);
        $retry->method('remember')->willReturnCallback(static function ($buyer, $store, $lines) use ($state): void {
            $state->restored = [$buyer, $store, $lines];
        });
        $retry->method('clear')->willReturnCallback(static function () use ($state): void {
            $state->restored = null;
        });
        return [new Order($config, $stores, $session, $checkout, $preview, $writer, $retry), $state, $quote, $fresh];
    }
}
