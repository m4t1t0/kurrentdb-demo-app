<?php

declare(strict_types=1);

namespace App\Domain\Order;

/** Command: deliver a shipped order. */
final readonly class DeliverOrder
{
    public function __construct(
/** @var non-empty-string */
        public string $orderId,
    ) {}
}
