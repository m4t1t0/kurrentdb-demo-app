<?php

declare(strict_types=1);

namespace App\Tests\KurrentDb;

use App\KurrentDb\KurrentDbMessageRepository;
use App\Tests\KurrentDb\Fixtures\OrderPaid;
use App\Tests\KurrentDb\Fixtures\OrderId;
use App\Tests\KurrentDb\Fixtures\OrderPlaced;
use EventSauce\EventSourcing\AggregateRootId;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\OffsetCursor;
use EventSauce\EventSourcing\UnableToPersistMessages;
use Kurrent\Amphp\AmphpKurrentClient;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Acceptance tests for the KurrentDB EventSauce message repository,
 * written BEFORE the implementation (ADR-0005: test-first for everything
 * that touches the wire). They run against the real KurrentDB in the
 * harness (make test).
 *
 * The contract these tests pin (ADR-0002):
 *  - one stream per aggregate: `<aggregate-root-type>-<id>`;
 *  - EventSauce headers travel in the KurrentDB event metadata (JSON),
 *    payloads as JSON data bytes;
 *  - versions are 1-based (EventSauce), revisions 0-based (KurrentDB):
 *    a batch starting at version v requires the stream to currently be at
 *    revision v - 2 (its next revision is v - 1), or NoStream when v = 1;
 *  - the EventSauce event id IS the KurrentDB event id (server-side
 *    dedupe makes retries idempotent);
 *  - WrongExpectedVersionException surfaces as UnableToPersistMessages;
 *  - the pagination cursor's offset IS the `$all` commit position to
 *    resume from (EventSauce OffsetCursor reused), and `$`-prefixed
 *    system events are never yielded.
 */
final class KurrentDbMessageRepositoryTest extends TestCase
{
    private const string AGGREGATE_TYPE = 'order';

    private AmphpKurrentClient $client;

    private KurrentDbMessageRepository $repository;

    protected function setUp(): void
    {
        $uri = \getenv('KURRENTDB_URI') ?: 'kurrentdb://kurrentdb:2113?Tls=false';
        $this->client = new AmphpKurrentClient($uri);
        // stream prefixes: retrieveAll/retrieveAllAfterVersion receive only
        // the id, so the type prefix of the stream name comes from an
        // explicit map (visible in the service wiring)
        $this->repository = new KurrentDbMessageRepository($this->client, [OrderId::class => 'order']);
    }

    #[Test]
    public function persisting_one_aggregate_writes_one_stream_with_gapless_revisions(): void
    {
        $id = $this->freshOrderId();
        $this->repository->persist(...$this->messages($id, 1, 3));

        $events = $this->client->readAll($this->streamName($id));

        self::assertCount(3, $events, 'expected 3 events on the stream');
        self::assertSame([0, 1, 2], \array_map(static fn (\Kurrent\ResolvedEvent $event): int => $event->revision, $events), 'revisions are 0,1,2');
        self::assertSame(
            'order_placed',
            $events[0]->eventType,
            'the KurrentDB event type is the EventSauce EVENT_TYPE header',
        );
    }

    #[Test]
    public function headers_survive_the_round_trip(): void
    {
        $id = $this->freshOrderId();
        $recordedAt = new \DateTimeImmutable('@' . \time());
        $eventId = \Kurrent\EventData::newId();
        $messages = $this->messages($id, 1, 1, [
            Header::EVENT_ID => $eventId,
            Header::TIME_OF_RECORDING => $recordedAt->format(Message::TIME_OF_RECORDING_FORMAT),
        ]);
        $original = $messages[0]->payload();
        self::assertInstanceOf(OrderPlaced::class, $original);

        $this->repository->persist(...$messages);
        $retrieved = $this->repository->retrieveAll($id);

        $message = \iterator_to_array($retrieved, false)[0] ?? null;
        self::assertNotNull($message);
        self::assertEquals($original, $message->payload(), 'payload deserializes to the original event');
        self::assertSame($eventId, $message->header(Header::EVENT_ID));
        self::assertSame('order_placed', $message->header(Header::EVENT_TYPE));
        self::assertSame(1, $message->aggregateVersion());
        self::assertEquals($id, $message->aggregateRootId());
        self::assertSame(self::AGGREGATE_TYPE, $message->aggregateRootType());
        self::assertEquals(
            $recordedAt,
            $message->timeOfRecording(),
            'the recording time round-trips through the metadata',
        );
    }

    #[Test]
    public function payloads_are_stored_as_json(): void
    {
        $id = $this->freshOrderId();
        $this->repository->persist(...$this->messages($id, 1, 1));

        $event = $this->client->readAll($this->streamName($id))[0] ?? null;
        self::assertNotNull($event);
        self::assertSame('application/json', $event->contentType);
        $payload = \json_decode($event->data, true, 512, JSON_THROW_ON_ERROR);
        // object-hydrator serializes property names snake_cased (step-0 probe)
        self::assertIsArray($payload, 'payload must be a JSON object, got: ' . $event->data);
        self::assertArrayHasKey('order_id', $payload, 'payload JSON must carry snake_cased property names');
    }

    #[Test]
    public function a_stale_expected_version_is_a_unable_to_persist_messages(): void
    {
        $id = $this->freshOrderId();
        $this->repository->persist(...$this->messages($id, 1, 1));

        $this->repository->persist(...$this->messages($id, 2, 2));

        try {
            $this->repository->persist(...$this->messages($id, 2, 2));
            self::fail('a stale expected version must not pass');
        } catch (UnableToPersistMessages) {
            self::addToAssertionCount(1);
        }

        self::assertCount(3, $this->client->readAll($this->streamName($id)), 'the failed append must not have written anything');
    }

    #[Test]
    public function a_batch_spanning_two_aggregates_writes_two_streams(): void
    {
        $first = $this->freshOrderId();
        $second = $this->freshOrderId();

        $this->repository->persist(
            $this->message($first, 1, new OrderPlaced($first->toString(), 10.0)),
            $this->message($second, 1, new OrderPlaced($second->toString(), 20.0)),
            $this->message($first, 2, new OrderPaid($first->toString(), 'card')),
        );

        self::assertCount(2, $this->client->readAll($this->streamName($first)), 'the first aggregate stream must carry 2 events');
        self::assertCount(1, $this->client->readAll($this->streamName($second)), 'the second aggregate stream must carry 1 event');
    }

    #[Test]
    public function retrying_with_the_same_event_ids_does_not_duplicate(): void
    {
        $id = $this->freshOrderId();
        $messages = $this->messages($id, 1, 2);

        try {
            $this->repository->persist(...$messages);
            $this->repository->persist(...$messages);
        } catch (UnableToPersistMessages) {
            // a duplicate-id append may be rejected server-side; either way
            // the stream must not grow (KurrentDB dedupes by event id)
        }

        $events = $this->client->readAll($this->streamName($id));
        self::assertCount(2, $events, 'event ids must dedupe, stream grew to ' . \count($events));
        $readIds = \array_map(static fn (\Kurrent\ResolvedEvent $event): string => $event->eventId, $events);
        $writtenIds = \array_map(
            static fn (Message $message): int|string|array|\EventSauce\EventSourcing\AggregateRootId|bool|float|null => $message->header(Header::EVENT_ID),
            $messages,
        );
        \sort($readIds);
        \sort($writtenIds);
        self::assertSame($writtenIds, $readIds, 'the read-back event ids are the written ones');
    }

    #[Test]
    public function retrieve_all_returns_the_aggregates_messages_in_order(): void
    {
        $id = $this->freshOrderId();
        $this->repository->persist(
            $this->message($id, 1, new OrderPlaced($id->toString(), 10.0)),
            $this->message($id, 2, new OrderPaid($id->toString(), 'card')),
            $this->message($id, 3, new OrderPlaced($id->toString(), 12.5)),
        );

        $messages = \iterator_to_array($this->repository->retrieveAll($id), false);

        self::assertCount(3, $messages);
        self::assertInstanceOf(OrderPlaced::class, $messages[0]->payload());
        self::assertInstanceOf(OrderPaid::class, $messages[1]->payload());
        self::assertInstanceOf(OrderPlaced::class, $messages[2]->payload());
        self::assertSame([1, 2, 3], \array_map(
            static fn (Message $message): int => $message->aggregateVersion(),
            $messages,
        ));
    }

    #[Test]
    public function retrieve_all_after_version_returns_only_later_versions(): void
    {
        $id = $this->freshOrderId();
        $this->repository->persist(
            $this->message($id, 1, new OrderPlaced($id->toString(), 10.0)),
            $this->message($id, 2, new OrderPaid($id->toString(), 'card')),
            $this->message($id, 3, new OrderPlaced($id->toString(), 12.5)),
        );

        $messages = \iterator_to_array($this->repository->retrieveAllAfterVersion($id, 2), false);

        self::assertCount(1, $messages);
        self::assertSame(3, $messages[0]->aggregateVersion());
    }

    #[Test]
    public function retrieve_all_returns_the_last_aggregate_version_as_its_generator_return(): void
    {
        $id = $this->freshOrderId();
        $this->repository->persist(
            $this->message($id, 1, new OrderPlaced($id->toString(), 10.0)),
            $this->message($id, 2, new OrderPaid($id->toString(), 'card')),
            $this->message($id, 3, new OrderPlaced($id->toString(), 12.5)),
        );

        $generator = $this->repository->retrieveAll($id);
        \iterator_to_array($generator, false);

        // EventSauce's reconstituteFromEvents() seeds the replayed
        // aggregate's version from the generator return
        self::assertSame(3, $generator->getReturn());
    }

    #[Test]
    public function retrieve_all_after_version_returns_the_last_aggregate_version_as_its_generator_return(): void
    {
        $id = $this->freshOrderId();
        $this->repository->persist(
            $this->message($id, 1, new OrderPlaced($id->toString(), 10.0)),
            $this->message($id, 2, new OrderPaid($id->toString(), 'card')),
            $this->message($id, 3, new OrderPlaced($id->toString(), 12.5)),
        );

        $generator = $this->repository->retrieveAllAfterVersion($id, 2);
        \iterator_to_array($generator, false);

        self::assertSame(3, $generator->getReturn());
    }

    #[Test]
    public function paginate_skips_system_events_and_resumes_from_its_cursor(): void
    {
        $ids = [$this->freshOrderId(), $this->freshOrderId()];
        $writtenIds = [];
        foreach ($ids as $id) {
            $messages = $this->messages($id, 1, 2);
            $this->repository->persist(...$messages);
            foreach ($messages as $message) {
                $eventId = $message->header(Header::EVENT_ID);
                \is_string($eventId) && $writtenIds[] = $eventId;
            }
        }

        // small pages force several resumes; each page's return value is
        // the cursor for the next page. The loop follows CURSOR progress,
        // not page emptiness: a page holding only filtered-out system
        // events is empty yet still advances the cursor. NOTE: with
        // --run-projections=All the log is flooded with $-events (the read
        // limit counts scanned events, not returned ones), so pages use a
        // generous limit to keep the walk short.
        $cursor = OffsetCursor::fromStart(100);
        $seenIds = [];
        $sawSystemEventTypes = false;
        for ($pages = 0; $pages < 50; ++$pages) {
            $generator = $this->repository->paginate($cursor);
            $pageIds = [];
            foreach ($generator as $message) {
                self::assertInstanceOf(Message::class, $message);
                $eventType = $message->header(Header::EVENT_TYPE);
                \is_string($eventType) && \str_starts_with($eventType, '$') && $sawSystemEventTypes = true;
                $eventId = $message->header(Header::EVENT_ID);
                \is_string($eventId) && $pageIds[] = $eventId;
            }
            $seenIds = \array_merge($seenIds, $pageIds);
            $next = $generator->getReturn();
            self::assertInstanceOf(OffsetCursor::class, $next);
            if ($next->toString() === $cursor->toString()) {
                break; // no progress = exhausted
            }
            $cursor = $next;
        }

        self::assertFalse($sawSystemEventTypes, 'pagination must never yield $-prefixed system events');
        self::assertSame(\array_unique($seenIds), $seenIds, 'cursor resumes must not repeat events');
        foreach ($writtenIds as $eventId) {
            self::assertContains($eventId, $seenIds, "event {$eventId} was never yielded by pagination");
        }
    }

    // ── helpers ──────────────────────────────────────────────────────

    private function freshOrderId(): OrderId
    {
        $idString = \Kurrent\EventData::newId();
        $idString !== '' || self::fail('the client id generator returned an empty id');

        return OrderId::fromString($idString);
    }

    private function streamName(AggregateRootId $id): string
    {
        return self::AGGREGATE_TYPE . '-' . $id->toString();
    }

    /**
     * @param array<string, mixed> $extraHeaders
     * @return list<Message>
     */
    private function messages(AggregateRootId $id, int $firstVersion, int $count, array $extraHeaders = []): array
    {
        $messages = [];
        for ($version = $firstVersion; $version < $firstVersion + $count; ++$version) {
            $payload = $version === $firstVersion
                ? new OrderPlaced($id->toString(), 10.0 + $version)
                : new OrderPaid($id->toString(), 'card');
            $messages[] = $this->message($id, $version, $payload, $extraHeaders);
        }

        return $messages;
    }

    /**
     * @param array<string, mixed> $extraHeaders
     */
    private function message(AggregateRootId $id, int $version, object $payload, array $extraHeaders = []): Message
    {
        $headers = $extraHeaders + [
            Header::AGGREGATE_ROOT_ID => $id,
            Header::AGGREGATE_ROOT_TYPE => self::AGGREGATE_TYPE,
            Header::AGGREGATE_ROOT_VERSION => $version,
            Header::EVENT_TYPE => 'order_placed',
            Header::EVENT_ID => \Kurrent\EventData::newId(),
            Header::TIME_OF_RECORDING => (new \DateTimeImmutable('@' . \time()))
                ->format(Message::TIME_OF_RECORDING_FORMAT),
        ];

        return new Message($payload, $headers);
    }
}
