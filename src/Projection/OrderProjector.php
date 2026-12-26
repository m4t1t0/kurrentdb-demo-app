<?php

declare(strict_types=1);

namespace App\Projection;

use App\Domain\Order\OrderDelivered;
use App\Domain\Order\OrderPaid;
use App\Domain\Order\OrderPlaced;
use App\Domain\Order\OrderShipped;
use App\Domain\Order\OrderStatus;
use App\Entity\OrderSummary;
use App\Entity\ProjectionCheckpoint;
use Doctrine\ORM\EntityManagerInterface;
use EventSauce\EventSourcing\Serialization\ObjectMapperPayloadSerializer;
use EventSauce\EventSourcing\Serialization\PayloadSerializer;
use Kurrent\Position;
use Kurrent\ResolvedEvent;

/**
 * Projects order events into the {@see OrderSummary} read model.
 *
 * The events are decoded through the same EventSauce codec the adapter
 * writes with (payload class from the `__event_class` metadata key, then
 * hydration) — the projector matches on event OBJECTS, not on wire JSON
 * keys (whose names are snake_cased, per ADR-0002's serialization
 * decision).
 *
 * The state function is deterministic and the catch-up subscription
 * replays in `$all` order, so re-running the projection over the same
 * events is idempotent without a processed-events table.
 */
final readonly class OrderProjector
{
    public const string CHECKPOINT_NAME = 'orders';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private PayloadSerializer $payloadSerializer = new ObjectMapperPayloadSerializer(),
    ) {
    }

    /**
     * The `$all` anchor the consumer resumes from: the persisted
     * checkpoint, or null when the projection has none yet (replay from
     * the start of the log).
     */
    public function startPosition(): ?Position
    {
        $checkpoint = $this->entityManager->find(ProjectionCheckpoint::class, self::CHECKPOINT_NAME);

        return $checkpoint instanceof ProjectionCheckpoint
            ? new Position($checkpoint->position(), $checkpoint->position())
            : null;
    }

    public function project(ResolvedEvent $event): void
    {
        $payload = $this->decode($event);

        $orderId = match (true) {
            $payload instanceof OrderPlaced, $payload instanceof OrderPaid,
            $payload instanceof OrderShipped, $payload instanceof OrderDelivered => $payload->orderId,
            default => null,
        };

        $summary = null;
        if ($orderId !== null) {
            $summary = $this->entityManager->find(OrderSummary::class, $orderId)
                ?? new OrderSummary($orderId);
            $status = match ($payload::class) {
                OrderPlaced::class => OrderStatus::Placed,
                OrderPaid::class => OrderStatus::Paid,
                OrderShipped::class => OrderStatus::Shipped,
                OrderDelivered::class => OrderStatus::Delivered,
            };
            $total = $payload instanceof OrderPlaced ? $payload->total : $summary->total();
            // revision is 0-based; the aggregate version is 1-based
            $summary->apply($status->value, $total, $event->revision + 1);
            $this->entityManager->persist($summary);
        }

        // the checkpoint advances for every delivered event — including
        // non-order events that pass the stream-prefix filter — so the
        // consumer never re-reads them after a restart
        $checkpoint = $this->entityManager->find(ProjectionCheckpoint::class, self::CHECKPOINT_NAME)
            ?? new ProjectionCheckpoint(self::CHECKPOINT_NAME);
        $checkpoint->move($event->position->commitPosition);
        $this->entityManager->persist($checkpoint);

        $this->entityManager->flush();
        $this->entityManager->clear();
    }

    /**
     * Decodes a ResolvedEvent back into the EventSauce event object, or
     * null when the event is not one of this application's events.
     */
    private function decode(ResolvedEvent $event): ?object
    {
        if ($event->metadata === null) {
            return null;
        }
        $headers = \json_decode($event->metadata, true);
        $eventClass = \is_array($headers) ? ($headers['__event_class'] ?? null) : null;
        if (!\is_string($eventClass) || !\class_exists($eventClass)) {
            return null;
        }
        $payloadData = \json_decode($event->data, true);
        if (!\is_array($payloadData)) {
            return null;
        }

        try {
            return $this->payloadSerializer->unserializePayload($eventClass, $payloadData);
        } catch (\Throwable) {
            return null;
        }
    }
}
