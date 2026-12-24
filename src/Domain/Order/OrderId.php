<?php

declare(strict_types=1);

namespace App\Domain\Order;

use EventSauce\EventSourcing\AggregateRootId;
use Kurrent\EventData;

/**
 * Aggregate root id for orders; the wire form is a UUID string.
 *
 * generate() reuses the client's RFC 4122 v4 generator — the same one the
 * storage layer uses for event ids, so no second UUID implementation is
 * added to the app.
 */
final readonly class OrderId implements AggregateRootId
{
    public function __construct(
        /** @var non-empty-string */
        private string $id,
    )
    {
    }

    public static function generate(): self
    {
        // the client's newId() builds a UUID from 16 random bytes with
        // version/variant bits set — never empty
        /** @var non-empty-string $idString */
        $idString = EventData::newId();

        return new self($idString);
    }

    /** @return non-empty-string */
    public function toString(): string
    {
        return $this->id;
    }

    /** @param non-empty-string $aggregateRootId */
    public static function fromString(string $aggregateRootId): static
    {
        return new self($aggregateRootId);
    }
}
