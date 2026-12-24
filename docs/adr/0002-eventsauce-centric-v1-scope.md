# EventSauce in v1 — the demo is EventSauce-centric, not client-direct

**Status: ACCEPTED (2026-12-17) — scope and open points A, B, C all
decided with the recommended options**

## The conflict this ADR resolves

Two decisions dated the same day disagree:

- The client repo's spec (2026-12-17): *"v1 scope: the client used directly
  (raw events), EventSauce integration as a possible v2."*
- The owner's request for this session (2026-12-17): *"a demo app based on
  **FrankenPHP and EventSauce**."*

The spec's "possible v2" also predates the client reaching v1.0.0: the
adapter-gating rule (*"Adapters (EventSauce / Ecotone): started only after
the client API has stabilized"*) is now satisfied — the API surface is
frozen and tagged. The blocker the rule guarded against is gone.

## Scope options considered

1. **Follow the spec as written** — v1 is client-direct; EventSauce waits
   for a v2 milestone in this same repo. REJECTED as the v1 shape: it
   ignores the owner's explicit request and ships the weaker demo (the
   raw-client demo already exists upstream as `examples/quickstart.php`).
2. **EventSauce-centric v1** — the app is an EventSauce application;
   KurrentDB storage is provided by a `KurrentDbMessageRepository`
   implementing EventSauce's `MessageRepository` contract on top of
   `m4t1t0/kurrentdb-client`. CHOSEN.
3. **Both layers shipped in v1** — option 2 PLUS a raw-client endpoint
   mirroring the upstream quickstart. KEPT as an optional add-on, cut if it
   bloats the demo: the upstream quickstart already fills the raw-client
   teaching role.

## What the adapter must actually do (verified against EventSauce `main`)

EventSauce's `MessageRepository` has **four** methods. Each maps onto the
frozen `KurrentClientInterface` as follows:

| EventSauce | KurrentDB client | Notes |
|---|---|---|
| `persist(Message ...$messages)` | `append()` once per stream | grouped by `__aggregate_root_id`; headers serialized into the event's **metadata bytes** |
| `retrieveAll(AggregateRootId)` | `reader()` (lazy) | headers rebuilt from metadata, payload deserialized |
| `retrieveAllAfterVersion($id, $version)` | `reader()` from a revision | 1-based EventSauce version ↔ 0-based KurrentDB revision |
| `paginate(PaginationCursor)` | `readAllEvents()` on `$all` | the cursor encodes a KurrentDB `Position` |

Facts that constrain the design:

- **Versions.** EventSauce message headers carry a 1-based
  `__aggregate_root_version`; KurrentDB revisions are 0-based. A batch
  whose first message is version *v* requires the stream to currently be
  at revision *v − 2* — its next revision is *v − 1* — or `NoStream` when
  *v* = 1. (Corrected in the green phase: the first mapping, "exact
  revision v − 1", described the next revision, not the last existing
  one the server compares against.) EventSauce's optimistic concurrency
  and KurrentDB's expected-state guard are the same mechanism.
- **No core retry.** `EventSourcedAggregateRootRepository::persistEvents`
  stamps headers and calls `persist()` once. Conflict handling is the
  repository's job: a `WrongExpectedVersionException` must surface as
  EventSauce's `UnableToPersistMessages`.
- **One stream per aggregate.** Stream name derives from the
  `__aggregate_root_type` + `__aggregate_root_id` headers.
- **`paginate` sees system events.** The client deliberately does not hide
  `$`-prefixed streams (upstream CODING_STANDARDS rule 6), so the adapter
  filters non-application events itself (client server-side `$all` filter).
- **The blocking surface fits.** The client API is blocking (one Revolt
  suspension per call, upstream ADR-0011); EventSauce is synchronous.
  Reuse of one client across requests inside a FrankenPHP worker is an
  assumption the demo verifies by acceptance test (ADR-0003).

## Decisions on the finer points

### A. Multi-aggregate `persist()` is not atomic — ALLOWED, DOCUMENTED

`persist()` may receive messages for several aggregates. KurrentDB has no
cross-stream transaction, so after grouping, stream A can succeed while
stream B fails — leaving a partial write.

- **A1 (DECIDED):** group and append per stream in a deterministic
  order; document the non-atomicity prominently; the demo's commands
  touch one aggregate each. A failed batch surfaces as
  `UnableToPersistMessages` naming the streams that did land.
- **A2:** reject multi-aggregate batches up front with a clear exception —
  REJECTED: disables a legitimate EventSauce usage (process managers).
- **A3:** compensate on failure — REJECTED: KurrentDB deletes are not a
  rollback and would race live readers.

### B. Payload serialization — JSON

- **B1 (DECIDED):** JSON payloads with public-readonly-property event
  classes — events are readable in the KurrentDB UI, which is a large part
  of a demo's value.
- **B2:** stock PHP `serialize()` — REJECTED: payloads opaque in the
  database.

### C. Where the adapter ships — IN THIS REPO

- **C1 (DECIDED):** in this repo under the app's `src/` as application
  code; extraction into a Packagist package (`m4t1t0/kurrentdb-eventsauce`)
  stays a separate later decision, once the demo has proved the design.
- **C2:** publish it as a package from day one — REJECTED: premature, the
  contract (stream naming, header layout, cursor format) is still being
  discovered.

## Verified at step 0 (2026-12-20)

- **Serialization (decision B) has a working mechanism**: EventSauce's
  `ObjectMapperPayloadSerializer` (`eventsauce/object-hydrator 1.8.0`)
  round-trips a public-readonly-property event through JSON, verified in
  the actual runtime. The adapter JSON-encodes `serializePayload()`'s
  array into `EventData::json()`. Note: JSON keys come out snake_cased
  (`{"order_id":"order-1",…}`) — the payload contract, recorded here so
  upcasting later is not surprised by it.
- **Event-id passthrough is supported by the client**: `EventData::json()`
  accepts an explicit event id and a metadata array, so the EventSauce
  `__event_id` header becomes the KurrentDB event id itself — the server
  dedupes by id, which makes adapter-level retries idempotent.
- **A cursor implementation exists**: EventSauce core ships
  `OffsetCursor`; the adapter wraps the KurrentDB commit position in it.
  A dedicated prepare-aware cursor remains the fallback if `$>` link
  pairing shows re-read problems.
- Versions verified installing together on PHP 8.5.13: `eventsauce/eventsauce 3.9.1`,
  `eventsauce/object-hydrator 1.8.0`, `symfony/framework-bundle 8.2.2`,
  `doctrine/orm 3.8.0` (ADR-0003's Verified section carries the rest).

## Consequences

- The client spec's *"v1 scope: the client used directly"* line is amended
  when this ADR is accepted. *(Done 2026-12-17: `kurrentdb-php/docs/product-spec.md`
  §Test-project growth layers and the handoff §6 now state the
  EventSauce-adapter scope.)*
- The adapter gets acceptance tests against a real KurrentDB in Docker
  before its implementation is finished (ADR-0005).
- Still v2 candidates: a published adapter package, Ecotone/prooph
  adapters, an async (Revolt-native) consumer.
