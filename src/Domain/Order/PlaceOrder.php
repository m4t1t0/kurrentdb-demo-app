<?php

declare(strict_types=1);

namespace App\Domain\Order;

use Symfony\Component\Validator\Constraints as Assert;

/** Command: place a new order. The handler generates the id. */
final readonly class PlaceOrder
{
    public function __construct(
        #[Assert\Positive]
        public float $total,
    ) {}
}
