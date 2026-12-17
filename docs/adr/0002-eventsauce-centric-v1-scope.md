# EventSauce in v1 — the demo is EventSauce-centric, not client-direct

**Status: PROPOSED (for discussion — 2026-12-17)**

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

## Options considered

1. **Follow the spec as written** — v1 is client-direct; EventSauce waits
   for a v2 milestone in this same repo. REJECTED as the v1 shape: it
   ignores the owner's explicit request and ships the weaker demo (the
   raw-client demo already exists upstream as `examples/quickstart.php`).
2. **EventSauce-centric v1** — the app is an EventSauce application;
   KurrentDB storage is provided by a `KurrentDbMessageRepository`
   implementing EventSauce's `MessageRepository` contract on top of
   `m4t1t0/kurrentdb-client`. CHOSEN.
3. **Both layers shipped in v1** — the EventSauce app of option 2 PLUS a
   raw-client endpoint mirroring the upstream quickstart for side-by-side
   comparison. KEPT as an optional add-on, explicitly cut if it bloats the
   demo: the upstream quickstart already fills the raw-client teaching
   role, and this repo should not duplicate it by default.

## Decision (recommended)

Option 2. The demo's centerpiece is the adapter: an EventSauce
`MessageRepository` backed by KurrentDB streams, proving the published
client is consumable by a real event-sourcing stack end user.

### The adapter design (sketch to react to)

- **Stream per aggregate**: `orders-<aggregate-root-id>` — EventSauce's
  per-aggregate model maps 1:1 onto KurrentDB streams.
- **Persist**: one KurrentDB `append()` per EventSauce `persist()` call,
  events as `EventData::json(type, payload)` with the EventSauce message
  header (eventId, recordedAt, aggregate version) in the event **metadata
  bytes**, and `ExpectedStreamState` = the exact expected aggregate version
  (or `NoStream` at version 0) — EventSauce's optimistic concurrency and
  KurrentDB's expected-state guard become the same mechanism.
- **Retrieve**: `retrieveAll` / `retrieveAfterVersion` map to
  `readAll()` (eager) returning `ResolvedEvent`s upcast back into
  EventSauce `Message`s.
- **Why the blocking surface fits**: the shipped client API is blocking
  (one Revolt suspension per call, ADR-0011 upstream). EventSauce is a
  synchronous library. Inside a FrankenPHP worker each request runs on its
  own fiber, so the blocking suspension is per-request isolated — no
  cross-request interference, and no async surface needed.
- Message-repository **upcasting** and code generation use EventSauce's
  stock packages unchanged.

### Where the adapter ships

**In this repo, under the app's `src/`, as application code** — extraction
into a dedicated Packagist package (`m4t1t0/kurrentdb-eventsauce`) is a
follow-up decision deferred until the demo proves the design. This keeps
the spec's adapter-gating spirit (prove it in an app first) while
permitting the work now that v1.0.0 exists.

## Consequences

- The client spec's *"v1 scope: the client used directly"* line gets
  amended when this ADR is accepted (one sentence, same session).
- v2 candidates that stay v2: the published adapter package, Ecotone/prooph
  adapters, an async (Revolt-native) EventSauce consumer.
