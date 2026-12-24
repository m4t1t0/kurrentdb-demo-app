<?php

declare(strict_types=1);

namespace App\Tests\Domain\Order;

use App\Domain\Order\InvalidOrderTransition;
use App\Domain\Order\Order;
use App\Domain\Order\OrderDelivered;
use App\Domain\Order\OrderPaid;
use App\Domain\Order\OrderPlaced;
use App\Domain\Order\OrderShipped;
use App\Domain\Order\OrderStatus;
use App\Domain\Order\OrderId;
use Generator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Pure aggregate behavior: transitions, guards, and reconstitution —
 * no KurrentDB involved (the wire path is covered by
 * OrderReplayTest and the adapter's acceptance suite).
 */
final class OrderTest extends TestCase
{
    #[Test]
    public function placing_records_order_placed_and_starts_at_version_1(): void
    {
        $order = Order::place(OrderId::generate(), 129.0);

        self::assertSame(OrderStatus::Placed, $order->status());
        self::assertSame(129.0, $order->total());
        self::assertSame(1, $order->aggregateRootVersion());
        self::assertInstanceOf(OrderPlaced::class, $order->releaseEvents()[0] ?? null);
    }

    #[Test]
    public function the_full_lifecycle_reaches_version_4(): void
    {
        $order = Order::place(OrderId::generate(), 129.0);
        $order->pay('card');
        $order->ship('post');
        $order->deliver();

        self::assertSame(OrderStatus::Delivered, $order->status());
        self::assertSame(4, $order->aggregateRootVersion());
        self::assertCount(4, $order->releaseEvents());
    }

    #[Test]
    public function paying_a_delivered_order_is_rejected(): void
    {
        $order = Order::place(OrderId::generate(), 129.0);
        $order->pay('card');
        $order->ship('post');
        $order->deliver();

        try {
            $order->pay('card');
            self::fail('a delivered order cannot be paid');
        } catch (InvalidOrderTransition) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function shipping_before_paying_is_rejected(): void
    {
        $order = Order::place(OrderId::generate(), 129.0);

        try {
            $order->ship('post');
            self::fail('an unpaid order cannot be shipped');
        } catch (InvalidOrderTransition) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function delivering_before_shipping_is_rejected(): void
    {
        $order = Order::place(OrderId::generate(), 129.0);
        $order->pay('card');

        try {
            $order->deliver();
            self::fail('an unshipped order cannot be delivered');
        } catch (InvalidOrderTransition) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function replaying_the_events_reconstitutes_the_same_state(): void
    {
        $id = OrderId::generate();

        $order = Order::reconstituteFromEvents($id, $this->lifecycleEvents($id));

        self::assertSame(OrderStatus::Delivered, $order->status());
        self::assertSame(129.0, $order->total());
        self::assertSame(4, $order->aggregateRootVersion());
    }

    #[Test]
    public function replayed_aggregates_hold_no_unreleased_events(): void
    {
        $id = OrderId::generate();

        $order = Order::reconstituteFromEvents($id, $this->singleEventHistory($id));

        self::assertSame([], $order->releaseEvents());
    }

    /**
     * The version travels as the generator's return value — the same
     * convention the adapter's retrieveAll() implements.
     *
     * @return Generator<int, object, void, int>
     */
    private function lifecycleEvents(OrderId $id): Generator
    {
        yield new OrderPlaced($id->toString(), 129.0);
        yield new OrderPaid($id->toString(), 'card');
        yield new OrderShipped($id->toString(), 'post');
        yield new OrderDelivered($id->toString());

        return 4;
    }

    /**
     * @return Generator<int, object, void, int>
     */
    private function singleEventHistory(OrderId $id): Generator
    {
        yield new OrderPlaced($id->toString(), 1.0);

        return 1;
    }
}
