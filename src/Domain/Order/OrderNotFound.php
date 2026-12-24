<?php

declare(strict_types=1);

namespace App\Domain\Order;

/**
 * Raised when a command targets an order that has no events in the store.
 * EventSauce reconstitutes an empty stream as a version-0 aggregate, so
 * {@see OrderHandler} uses version 0 as the not-found discriminator (the
 * API maps this to HTTP 404, distinct from InvalidOrderTransition's 422).
 */
final class OrderNotFound extends \RuntimeException
{
    public static function forId(OrderId $id): self
    {
        return new self(\sprintf('order %s not found', $id->toString()));
    }
}
