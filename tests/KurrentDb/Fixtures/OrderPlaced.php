<?php

declare(strict_types=1);

namespace App\Tests\KurrentDb\Fixtures;

/** Test fixture event: public readonly properties, JSON-serializable (ADR-0002, decision B). */
final readonly class OrderPlaced
{
    public function __construct(
        public string $orderId,
        public float $total,
    ) {}
}
