<?php

declare(strict_types=1);

namespace App\Domain\Order;

/** Raised when an order is placed; the starting state of the lifecycle. */
final readonly class OrderPlaced
{
    public function __construct(
        public string $orderId,
        public float $total,
    ) {}
}
