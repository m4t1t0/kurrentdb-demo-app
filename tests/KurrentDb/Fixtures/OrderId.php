<?php

declare(strict_types=1);

namespace App\Tests\KurrentDb\Fixtures;

use EventSauce\EventSourcing\AggregateRootId;

/** Test fixture aggregate id; the wire form is a UUID string. */
final readonly class OrderId implements AggregateRootId
{
    public function __construct(
        /** @var non-empty-string */
        private string $id,
    )
    {
    }

    /** @return non-empty-string */
    public function toString(): string
    {
        return $this->id;
    }

    public static function fromString(string $aggregateRootId): static
    {
        return new self($aggregateRootId);
    }
}
