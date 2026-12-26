<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * The order read model the projection consumer maintains (plan step 8).
 * One row per order; upserts are idempotent because the catch-up
 * subscription replays the same events in the same order.
 */
#[ORM\Entity]
#[ORM\Table(name: 'order_summaries')]
final class OrderSummary
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'order_id', type: 'string', length: 36)]
        private readonly string $orderId,
        #[ORM\Column(type: 'string', length: 16)]
        private string $status = 'draft',
        #[ORM\Column(type: 'float')]
        private float $total = 0.0,
        #[ORM\Column(type: 'integer')]
        private int $version = 0,
    ) {
    }

    /** The projection state function: every event maps to a status. */
    public function apply(string $status, float $total, int $version): void
    {
        $this->status = $status;
        $this->total = $total;
        $this->version = $version;
    }

    public function status(): string
    {
        return $this->status;
    }

    public function total(): float
    {
        return $this->total;
    }

    public function version(): int
    {
        return $this->version;
    }

    public function orderId(): string
    {
        return $this->orderId;
    }
}
