<?php

declare(strict_types=1);

namespace App\Domain\Order;

/** Raised when a paid order is shipped. */
final readonly class OrderShipped
{
    public function __construct(
        public string $orderId,
        public string $carrier,
    ) {}
}
