<?php

declare(strict_types=1);

namespace App\Domain\Order;

/**
 * Application service: commands go in, state changes are persisted through
 * {@see OrderRepository}. Every command touches exactly one order — the
 * documented safe path for the non-atomic multi-aggregate persist
 * (ADR-0002, decision A).
 */
final readonly class OrderHandler
{
    public function __construct(private OrderRepository $orders)
    {
    }

    public function place(PlaceOrder $command): OrderId
    {
        $order = Order::place(OrderId::generate(), $command->total);
        $this->orders->persist($order);

        return $order->aggregateRootId();
    }

    public function show(OrderId $orderId): Order
    {
        return $this->existing($orderId);
    }

    public function pay(PayOrder $command): void
    {
        $order = $this->existing(OrderId::fromString($command->orderId));
        $order->pay($command->method);
        $this->orders->persist($order);
    }

    public function ship(ShipOrder $command): void
    {
        $order = $this->existing(OrderId::fromString($command->orderId));
        $order->ship($command->carrier);
        $this->orders->persist($order);
    }

    public function deliver(DeliverOrder $command): void
    {
        $order = $this->existing(OrderId::fromString($command->orderId));
        $order->deliver();
        $this->orders->persist($order);
    }

    private function existing(OrderId $orderId): Order
    {
        $order = $this->orders->retrieve($orderId);
        // EventSauce reconstitutes an empty stream as a version-0 draft;
        // a real order always carries at least one event
        $order->aggregateRootVersion() > 0 || throw OrderNotFound::forId($orderId);

        return $order;
    }
}
