<?php

declare(strict_types=1);

namespace App\Domain\Order;

use App\KurrentDb\KurrentDbMessageRepository;
use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\DefaultHeadersDecorator;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\ExplicitlyMappedClassNameInflector;

/**
 * The order aggregate's repository: EventSauce's stock rehydrating
 * repository on the KurrentDB message repository (ADR-0002). A thin,
 * typed subclass keeps the aggregate class out of every call site.
 *
 * The explicitly mapped inflector gives the events SHORT wire types
 * (`order_placed`, not the inflected FQCN `app.domain.order.order_placed`)
 * — the KurrentDB event type is what the projection consumes and what the
 * database UI shows. NOTE: the mapped inflector must be passed to BOTH the
 * repository (aggregate type headers) AND an explicit decorator (event
 * type headers) — the repository's implicit default decorator builds its
 * own stock inflector and ignores the custom one.
 *
 * @extends EventSourcedAggregateRootRepository<Order>
 */
final class OrderRepository extends EventSourcedAggregateRootRepository
{
    public function __construct(KurrentDbMessageRepository $messages)
    {
        parent::__construct(
            Order::class,
            $messages,
            decorator: new DefaultHeadersDecorator(self::inflector()),
            classNameInflector: self::inflector(),
        );
    }

    public static function inflector(): ClassNameInflector
    {
        return new ExplicitlyMappedClassNameInflector([
            Order::class => 'order',
            OrderPlaced::class => 'order_placed',
            OrderPaid::class => 'order_paid',
            OrderShipped::class => 'order_shipped',
            OrderDelivered::class => 'order_delivered',
        ]);
    }
}
