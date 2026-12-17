# Demo domain and flows: the orders lifecycle

**Status: PROPOSED (revised 2026-12-17 after ADR-0002/0003 — pending the
owner's review)**

## Decision (recommended)

The demo follows the **orders domain** already used by the upstream
quickstart (`order-placed` / `order-paid` / `order-shipped` /
`order-delivered`, stream `orders-42`). Continuity wins: a reader who saw
the client's quickstart recognizes the same story here at application
scale, and the event types are already proven against the wire.

An alternative would be a fresh domain (e.g. books — the owner's other
projects), but it buys no extra signal while forcing readers to learn two
stories.

Consequences of the accepted ADRs for the domain code:

- **Event classes use public readonly properties** — payloads are stored
  as JSON (ADR-0002, decision B), so the events are readable in the
  KurrentDB UI.
- **Each command touches exactly one aggregate** (one order) — the
  documented safe path for the non-atomic multi-aggregate `persist()`
  (ADR-0002, decision A).

## Flows (the demo surface)

1. **Command → events** (`POST /orders`, `POST /orders/{id}/pay`,
   `POST /orders/{id}/ship`, …): the controller calls the order's
   aggregate; the raised events go through the `KurrentDbMessageRepository`
   into one KurrentDB stream per order. Optimistic concurrency is
   KurrentDB's expected-state guard surfacing as EventSauce's
   `UnableToPersistMessages`, which the API maps to an HTTP `409`.
2. **Replay read** (`GET /orders/{id}`): EventSauce reconstructs the
   aggregate by replaying the stream through the adapter — demonstrating
   `retrieveAll` → the client's lazy `reader()` → deserialized messages.
3. **List from the read model** (`GET /orders`): served from a projection,
   not from event replay — the read side of CQRS, and the reason the
   projection below exists.
4. **Projection consumer** (separate process, ADR-0003): a catch-up
   subscription (`subscribeToStream` on `$all` with a stream-prefix
   filter, or per-order streams) consumes order events and maintains the
   read model. It runs as a Symfony console command with its own client,
   never inside a request worker.

## Read-model storage

Deliberately boring: **Doctrine ORM + SQLite** — what the Symfony skeleton
provides. The demo's variable is KurrentDB, not the read store; a second
exotic store would dilute it.

## Open point

**Projection scope of the subscription.** Subscribing to `$all` with a
stream-prefix filter is one subscription for every order (the realistic
projection shape); subscribing per order stream is simpler but needs a
subscription per order. Recommended: `$all` with a filter — decided when
the consumer is built, recorded here.
