<?php

declare(strict_types=1);

namespace App\Domain\Order;

/** Raised when a placed order is paid. */
final readonly class OrderPaid
{
    public function __construct(
        public string $orderId,
        public string $method,
    ) {}
}
