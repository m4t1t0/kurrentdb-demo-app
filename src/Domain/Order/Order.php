<?php

declare(strict_types=1);

namespace App\Domain\Order;

use EventSauce\EventSourcing\AggregateRoot;
use EventSauce\EventSourcing\AggregateRootBehaviour;

/**
 * The order aggregate: one command per lifecycle step, each recording one
 * event. Guards reject invalid transitions with
 * {@see InvalidOrderTransition} (HTTP 422 at the API edge).
 *
 * @implements AggregateRoot<OrderId>
 */
final class Order implements AggregateRoot
{
    /** @use AggregateRootBehaviour<OrderId> */
    use AggregateRootBehaviour;

    private OrderStatus $status = OrderStatus::Draft;

    private null|float $total = null;

    private function __construct(OrderId $orderId)
    {
        $this->aggregateRootId = $orderId;
    }

    public static function place(OrderId $orderId, float $total): self
    {
        $order = new self($orderId);
        $order->recordThat(new OrderPlaced($orderId->toString(), $total));

        return $order;
    }

    public function status(): OrderStatus
    {
        return $this->status;
    }

    public function total(): null|float
    {
        return $this->total;
    }

    /** @phpstan-ignore-next-line method.unused (dispatched dynamically by the AggregateAlwaysAppliesEvents trait) */
    private function applyOrderPlaced(OrderPlaced $event): void
    {
        $this->status = OrderStatus::Placed;
        $this->total = $event->total;
    }

    public function pay(string $method): void
    {
        $this->status === OrderStatus::Placed || throw new InvalidOrderTransition(
            \sprintf('order %s is %s; only a placed order can be paid', $this->aggregateRootId->toString(), $this->status->value),
        );
        $this->recordThat(new OrderPaid($this->aggregateRootId->toString(), $method));
    }

    public function ship(string $carrier): void
    {
        $this->status === OrderStatus::Paid || throw new InvalidOrderTransition(
            \sprintf('order %s is %s; only a paid order can be shipped', $this->aggregateRootId->toString(), $this->status->value),
        );
        $this->recordThat(new OrderShipped($this->aggregateRootId->toString(), $carrier));
    }

    public function deliver(): void
    {
        $this->status === OrderStatus::Shipped || throw new InvalidOrderTransition(
            \sprintf('order %s is %s; only a shipped order can be delivered', $this->aggregateRootId->toString(), $this->status->value),
        );
        $this->recordThat(new OrderDelivered($this->aggregateRootId->toString()));
    }

    /** @phpstan-ignore-next-line method.unused (dispatched dynamically by the AggregateAlwaysAppliesEvents trait) */
    private function applyOrderPaid(): void
    {
        $this->status = OrderStatus::Paid;
    }

    /** @phpstan-ignore-next-line method.unused (dispatched dynamically by the AggregateAlwaysAppliesEvents trait) */
    private function applyOrderShipped(): void
    {
        $this->status = OrderStatus::Shipped;
    }

    /** @phpstan-ignore-next-line method.unused (dispatched dynamically by the AggregateAlwaysAppliesEvents trait) */
    private function applyOrderDelivered(): void
    {
        $this->status = OrderStatus::Delivered;
    }
}
