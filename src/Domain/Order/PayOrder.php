<?php

declare(strict_types=1);

namespace App\Domain\Order;

/** Command: pay a placed order. */
final readonly class PayOrder
{
    public function __construct(
        /** @var non-empty-string */
        public string $orderId,
        public string $method,
    ) {}
}
