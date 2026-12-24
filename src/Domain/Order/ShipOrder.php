<?php

declare(strict_types=1);

namespace App\Domain\Order;

/** Command: ship a paid order. */
final readonly class ShipOrder
{
    public function __construct(
        /** @var non-empty-string */
        public string $orderId,
        public string $carrier,
    ) {}
}
