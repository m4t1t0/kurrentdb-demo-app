<?php

declare(strict_types=1);

namespace App\Domain\Order;

/** Raised when a shipped order is delivered; the end of the lifecycle. */
final readonly class OrderDelivered
{
    public function __construct(
        public string $orderId,
    ) {}
}
