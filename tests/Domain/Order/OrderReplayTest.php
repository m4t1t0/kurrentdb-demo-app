<?php

declare(strict_types=1);

namespace App\Tests\Domain\Order;

use App\Domain\Order\DeliverOrder;
use App\Domain\Order\InvalidOrderTransition;
use App\Domain\Order\OrderNotFound;
use App\Domain\Order\OrderRepository;
use App\Domain\Order\OrderStatus;
use App\Domain\Order\PayOrder;
use App\Domain\Order\PlaceOrder;
use App\Domain\Order\ShipOrder;
use App\KurrentDb\KurrentDbMessageRepository;
use Kurrent\Amphp\AmphpKurrentClient;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The wire path: place through the handler, reload through a FRESH
 * repository (new EventSauce state), assert the replayed aggregate equals
 * the original, then mutate the replayed aggregate — the mutation
 * exercises the reloaded version (this is what catches a retrieveAll()
 * generator that forgets to return the final aggregate version).
 *
 * Runs against the real KurrentDB in the harness (make test).
 */
final class OrderReplayTest extends TestCase
{
    private function repository(): OrderRepository
    {
        $client = new AmphpKurrentClient(\getenv('KURRENTDB_URI') ?: 'kurrentdb://kurrentdb:2113?Tls=false');

        return new OrderRepository(new KurrentDbMessageRepository($client, [\App\Domain\Order\OrderId::class => 'order']));
    }

    #[Test]
    public function a_replayed_order_equals_the_original_and_can_still_be_mutated(): void
    {
        $handler = new \App\Domain\Order\OrderHandler($this->repository());

        $orderId = $handler->place(new PlaceOrder(129.0));
        $original = $this->repository()->retrieve($orderId);
        self::assertSame(OrderStatus::Placed, $original->status());
        self::assertSame(129.0, $original->total());
        self::assertSame(1, $original->aggregateRootVersion());

        // mutate the REPLAYED aggregate through a fresh handler
        $replayHandler = new \App\Domain\Order\OrderHandler($this->repository());
        $replayHandler->pay(new PayOrder($orderId->toString(), 'card'));

        $paid = $this->repository()->retrieve($orderId);
        self::assertSame(OrderStatus::Paid, $paid->status());
        self::assertSame(2, $paid->aggregateRootVersion());
    }

    #[Test]
    public function the_full_lifecycle_survives_replay(): void
    {
        $handler = new \App\Domain\Order\OrderHandler($this->repository());
        $orderId = $handler->place(new PlaceOrder(42.5));
        $handler->pay(new PayOrder($orderId->toString(), 'invoice'));
        $handler->ship(new ShipOrder($orderId->toString(), 'post'));
        $handler->deliver(new DeliverOrder($orderId->toString()));

        $order = $this->repository()->retrieve($orderId);
        self::assertSame(OrderStatus::Delivered, $order->status());
        self::assertSame(4, $order->aggregateRootVersion());
    }

    #[Test]
    public function paying_an_unknown_order_raises_order_not_found(): void
    {
        $handler = new \App\Domain\Order\OrderHandler($this->repository());

        try {
            $handler->pay(new PayOrder(\App\Domain\Order\OrderId::generate()->toString(), 'card'));
            self::fail('a pay command for an unknown order must fail');
        } catch (OrderNotFound) {
            // EventSauce reconstitutes an empty stream as a version-0
            // draft; the handler turns that into OrderNotFound (404)
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function double_payment_hits_the_expected_version_guard(): void
    {
        $handler = new \App\Domain\Order\OrderHandler($this->repository());
        $orderId = $handler->place(new PlaceOrder(10.0));
        $handler->pay(new PayOrder($orderId->toString(), 'card'));

        // a second pay reloads a Paid order → the aggregate guard rejects
        // it before any write (InvalidOrderTransition, not a wire conflict)
        try {
            $handler->pay(new PayOrder($orderId->toString(), 'card'));
            self::fail('a paid order cannot be paid twice');
        } catch (InvalidOrderTransition) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function ship_of_an_unpaid_order_is_rejected(): void
    {
        $handler = new \App\Domain\Order\OrderHandler($this->repository());
        $orderId = $handler->place(new PlaceOrder(10.0));

        try {
            $handler->ship(new ShipOrder($orderId->toString(), 'post'));
            self::fail('an unpaid order cannot be shipped');
        } catch (InvalidOrderTransition) {
            self::addToAssertionCount(1);
        }
    }
}
