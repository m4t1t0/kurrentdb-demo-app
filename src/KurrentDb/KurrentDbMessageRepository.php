<?php

declare(strict_types=1);

namespace App\KurrentDb;

use EventSauce\EventSourcing\AggregateRootId;
use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\DotSeparatedSnakeCaseInflector;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageRepository;
use EventSauce\EventSourcing\OffsetCursor;
use EventSauce\EventSourcing\PaginationCursor;
use EventSauce\EventSourcing\Serialization\ObjectMapperPayloadSerializer;
use EventSauce\EventSourcing\Serialization\PayloadSerializer;
use EventSauce\EventSourcing\UnableToPersistMessages;
use EventSauce\EventSourcing\UnableToRetrieveMessages;
use Generator;
use Kurrent\EventData;
use Kurrent\Exception\KurrentException;
use Kurrent\Exception\WrongExpectedVersionException;
use Kurrent\ExpectedStreamState;
use Kurrent\KurrentClientInterface;
use Kurrent\Position;
use Kurrent\ReadFilter;
use Kurrent\ReadFilterKind;
use Kurrent\ReadOptions;
use Kurrent\ResolvedEvent;

/**
 * EventSauce {@see MessageRepository} backed by KurrentDB through the
 * published `m4t1t0/kurrentdb-client` (ADR-0002). One stream per aggregate.
 *
 * Contract:
 *  - Stream names: `<prefix>-<aggregate-root-id>`, with the prefix coming
 *    from `$streamPrefixes` (id class → prefix, e.g. `OrderId::class =>
 *    'order'`). Reads receive only the id, so the prefix MUST come from
 *    this map; persisting an id class without a registered prefix fails
 *    loudly. The `__aggregate_root_type` header is still recorded in the
 *    metadata verbatim; the map and the header must agree (both derive
 *    from the same aggregate type in this application).
 *  - Message headers travel as JSON metadata bytes; the payload as JSON
 *    data bytes via the {@see PayloadSerializer}. Property names serialize
 *    snake_cased (object-hydrator).
 *  - Versions are 1-based (EventSauce), revisions 0-based (KurrentDB): a
 *    batch starting at version v requires the stream to currently be at
 *    revision v - 2 (its next revision is v - 1), or `NoStream` when
 *    v = 1. Versions within a batch must be consecutive.
 *  - The EventSauce event id IS the KurrentDB event id (the server
 *    dedupes by id, so retries stay idempotent); when a message carries
 *    no `__event_id` header the adapter generates one — never regenerate
 *    per retry.
 *  - `WrongExpectedVersionException` (and transport failures) surface as
 *    EventSauce `UnableToPersistMessages` / `UnableToRetrieveMessages`;
 *    the persist message names the streams that did land (ADR-0002,
 *    decision A: multi-aggregate batches are per-stream appends and are
 *    NOT atomic across streams).
 *  - `paginate()` reads `$all` with a server-side exclusion of
 *    `$`-prefixed streams (this contract never hides system events by
 *    default). The cursor is EventSauce's {@see OffsetCursor} reused:
 *    its offset IS the next `$all` commit position to process; the read
 *    resumes from offset - 1 (inclusive) and skips events below the
 *    offset, because reading past the log end is a server error. Events
 *    that are not this application's EventSauce events are skipped there.
 */
final readonly class KurrentDbMessageRepository implements MessageRepository
{
    /** Metadata key carrying the payload's event class FQCN (for hydration on read). */
    public const string EVENT_CLASS = '__event_class';

    public function __construct(
        private KurrentClientInterface $client,
        /** @var array<class-string<AggregateRootId>, non-empty-string> */
        private array $streamPrefixes = [],
        private PayloadSerializer $payloadSerializer = new ObjectMapperPayloadSerializer(),
        private ClassNameInflector $inflector = new DotSeparatedSnakeCaseInflector(),
    ) {}

    public function persist(Message ...$messages): void
    {
        // group by stream; one append per stream, streams in a
        // deterministic (sorted) order
        /** @var array<string, list<EventData>> $groups */
        $groups = [];
        /** @var array<string, list<int>> $versions */
        $versions = [];
        foreach ($messages as $message) {
            $id = $message->aggregateRootId();
            $version = $message->header(Header::AGGREGATE_ROOT_VERSION);
            $id instanceof AggregateRootId && \is_int($version) || throw UnableToPersistMessages::dueTo(
                'message is missing its aggregate root id/version headers',
            );
            $stream = $this->streamName($id);
            $groups[$stream] ??= [];
            $groups[$stream][] = $this->toEventData($message, $id, $version);
            $versions[$stream] ??= [];
            $versions[$stream][] = $version;
        }
        \ksort($groups);

        /** @var list<string> $written */
        $written = [];
        foreach ($groups as $stream => $events) {
            $batch = $versions[$stream];
            $first = $batch[0];
            foreach ($batch as $index => $version) {
                $version === $first + $index || throw UnableToPersistMessages::dueTo(
                    \sprintf('versions in the batch for stream %s are not consecutive', $stream),
                );
            }
            $expected = $first === 1 ? ExpectedStreamState::NoStream : $first - 2;
            try {
                $this->client->append($stream, $events, $expected);
            } catch (WrongExpectedVersionException|KurrentException $e) {
                $already = $written === [] ? 'none' : \implode(', ', $written);
                throw UnableToPersistMessages::dueTo(
                    \sprintf(
                        'append to stream %s failed (streams written before the failure: %s)',
                        $stream,
                        $already,
                    ),
                    $e,
                );
            }
            $written[] = $stream;
        }
    }

    public function retrieveAll(AggregateRootId $id): Generator
    {
        $stream = $this->streamName($id);
        // the generator's return value IS the last aggregate version —
        // EventSauce's reconstituteFromEvents() seeds the replayed
        // aggregate's version from it
        $lastVersion = 0;
        foreach ($this->client->reader($stream, ReadOptions::stream()) as $event) {
            $message = $this->toMessage($event, $id);
            $lastVersion = $message->aggregateVersion();
            yield $message;
        }

        return $lastVersion;
    }

    public function retrieveAllAfterVersion(AggregateRootId $id, int $aggregateRootVersion): Generator
    {
        // 1-based EventSauce versions > v start at the 0-based revision v
        $stream = $this->streamName($id);
        $lastVersion = $aggregateRootVersion;
        foreach ($this->client->reader($stream, ReadOptions::stream($aggregateRootVersion)) as $event) {
            $message = $this->toMessage($event, $id);
            $lastVersion = $message->aggregateVersion();
            yield $message;
        }

        return $lastVersion;
    }

    public function paginate(PaginationCursor $cursor): Generator
    {
        $cursor instanceof OffsetCursor || throw new \LogicException(
            \sprintf('only %s cursors are supported by this repository', OffsetCursor::class),
        );
        // the cursor offset IS the next `$all` commit position to process.
        // The read resumes from offset - 1 (inclusive — always a position
        // the server accepts) and events below the offset are skipped:
        // reading from a position past the log end is a server error.
        $nextPosition = $cursor->offset();
        $readFrom = $nextPosition > 0 ? new Position($nextPosition - 1, $nextPosition - 1) : null;
        $filter = new ReadFilter(ReadFilterKind::StreamName, ['$'], false);

        $lastProcessed = $nextPosition - 1;
        foreach ($this->client->readAllEvents(ReadOptions::all($readFrom, limit: $cursor->limit(), filter: $filter)) as $event) {
            $commit = $event->position->commitPosition;
            if ($commit < $nextPosition) {
                continue; // already processed (the inclusive resume point)
            }
            $commit > $lastProcessed && $lastProcessed = $commit;
            $message = $this->toMessageOrNull($event);
            if ($message instanceof Message) {
                yield $message;
            }
        }

        return OffsetCursor::fromOffset($lastProcessed + 1, $cursor->limit());
    }

    private function streamName(AggregateRootId $id): string
    {
        $prefix = $this->streamPrefixes[$id::class] ?? null;
        \is_string($prefix) || throw new \LogicException(
            \sprintf(
                'no stream prefix registered for %s; pass it as $streamPrefixes[%s] => "order"',
                $id::class,
                $id::class,
            ),
        );

        return $prefix . '-' . $id->toString();
    }

    private function toEventData(Message $message, AggregateRootId $id, int $version): EventData
    {
        $payload = $message->payload();
        $eventType = $message->header(Header::EVENT_TYPE);
        if (!\is_string($eventType) || $eventType === '') {
            $eventType = $this->inflector->instanceToType($payload);
        }

        /** @var array<string, mixed> $headers */
        $headers = $message->headers();
        $headers[Header::AGGREGATE_ROOT_ID] = $id->toString();
        $headers[self::EVENT_CLASS] = $payload::class;
        $headers[Header::AGGREGATE_ROOT_VERSION] = $version;

        $eventId = $message->header(Header::EVENT_ID);
        $eventId = \is_string($eventId) && $eventId !== '' ? $eventId : EventData::newId();

        /** @var array<string, mixed> $payloadData */
        $payloadData = $this->payloadSerializer->serializePayload($payload);

        // EventData::json() encodes payload and metadata to JSON itself
        return EventData::json($eventType, $payloadData, $this->jsonSafe($headers), $eventId);
    }

    /**
     * Headers must be JSON-safe; AggregateRootId objects are stored in
     * their string form (they are rehydrated on read).
     *
     * @param array<string, mixed> $headers
     * @return array<string, mixed>
     */
    private function jsonSafe(array $headers): array
    {
        $safe = [];
        foreach ($headers as $key => $value) {
            $safe[$key] = $value instanceof AggregateRootId ? $value->toString() : $value;
        }

        return $safe;
    }

    private function toMessage(ResolvedEvent $event, ?AggregateRootId $knownId): Message
    {
        $message = $this->toMessageOrNull($event, $knownId);
        if (!$message instanceof Message) {
            throw UnableToRetrieveMessages::dueTo(
                \sprintf('event %s on stream %s is not a readable EventSauce event', $event->eventId, $event->streamName),
                new \RuntimeException($event->metadata ?? 'no metadata'),
            );
        }

        return $message;
    }

    /**
     * Rebuilds a Message from a KurrentDB event, or null when the event is
     * not one of this application's EventSauce events (foreign metadata,
     * missing headers, unregistered aggregate type) — pagination skips
     * those; per-aggregate reads treat them as an error.
     */
    private function toMessageOrNull(ResolvedEvent $event, ?AggregateRootId $knownId = null): ?Message
    {
        if ($event->metadata === null) {
            return null;
        }
        /** @var array<string, mixed>|null $headers */
        $headers = \json_decode($event->metadata, true);
        $eventClass = \is_array($headers) ? ($headers[self::EVENT_CLASS] ?? null) : null;
        if (!\is_array($headers)
            || !\is_string($eventClass)
            || !\class_exists($eventClass)
            || !\is_string($headers[Header::AGGREGATE_ROOT_TYPE] ?? null)
            || !\is_int($headers[Header::AGGREGATE_ROOT_VERSION] ?? null)
        ) {
            return null;
        }

        $id = $knownId ?? $this->rehydrateAggregateRootId($headers);
        if (!$id instanceof AggregateRootId) {
            return null;
        }

        $payloadData = \json_decode($event->data, true);
        if (!\is_array($payloadData)) {
            return null;
        }

        try {
            $payload = $this->payloadSerializer->unserializePayload($eventClass, $payloadData);
        } catch (\Throwable) {
            return null;
        }

        $headers[Header::AGGREGATE_ROOT_ID] = $id;

        return new Message($payload, $headers);
    }

    /**
     * Reverse lookup of the stream-prefix map: the stored
     * `__aggregate_root_type` must match a registered prefix for the id
     * object to be rehydratable.
     *
     * @param array<string, mixed> $headers
     */
    private function rehydrateAggregateRootId(array $headers): ?AggregateRootId
    {
        $idString = $headers[Header::AGGREGATE_ROOT_ID] ?? null;
        $type = $headers[Header::AGGREGATE_ROOT_TYPE];
        if (!\is_string($idString) || $idString === '' || !\is_string($type)) {
            return null;
        }
        $idClass = \array_flip($this->streamPrefixes)[$type] ?? null;
        if (!\is_string($idClass) || !\class_exists($idClass)) {
            return null;
        }

        try {
            return $idClass::fromString($idString);
        } catch (\Throwable) {
            return null;
        }
    }
}
