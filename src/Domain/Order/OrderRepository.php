<?php

declare(strict_types=1);

namespace App\Domain\Order;

use App\KurrentDb\KurrentDbMessageRepository;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;

/**
 * The order aggregate's repository: EventSauce's stock rehydrating
 * repository on the KurrentDB message repository (ADR-0002). A thin,
 * typed subclass keeps the aggregate class out of every call site.
 *
 * @extends EventSourcedAggregateRootRepository<Order>
 */
final class OrderRepository extends EventSourcedAggregateRootRepository
{
    public function __construct(KurrentDbMessageRepository $messages)
    {
        parent::__construct(Order::class, $messages);
    }
}
