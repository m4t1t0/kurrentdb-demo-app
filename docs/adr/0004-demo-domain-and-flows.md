# Demo domain and flows: the orders lifecycle

**Status: PROPOSED (for discussion — 2026-12-17)**

## Decision (recommended)

The demo follows the **orders domain** already used by the upstream
quickstart (`order-placed` / `order-paid` / `order-shipped` /
`order-delivered`, stream `orders-42`). Continuity wins: a reader who saw
the client's quickstart recognizes the same story here at application
scale, and the event types are already proven against the wire.

An alternative would be a fresh domain (e.g. books — the owner's other
projects), but it buys no extra signal while forcing readers to learn two
stories.

## Flows (the demo surface)

1. **Command → events** (`POST /orders`): a command hits an EventSauce
   `AggregateRoot`; the raised events go through the
   `KurrentDbMessageRepository` (ADR-0002) into one KurrentDB stream per
   order — optimistic concurrency via `ExpectedStreamState`.
2. **Read back** (`GET /orders/{id}`): EventSauce reconstructs the
   aggregate by replaying the stream through the adapter — demonstrating
   `retrieveAll` → `readAll()` → upcast.
3. **Projection via live subscription**: a catch-up subscription
   (`subscribeToStream`, the `CatchupSubscribable` capability) consumes
   order events and maintains a read model — the demo of subscriptions in
   an app context, not a script context.
4. **Lifecycle demo**: the worker's shutdown path calls the client's
   `close()` (upstream ADR-0011) — the lifecycle rule shown where it
   actually matters, in a long-running worker.

## Read-model storage

Deliberately boring: whatever the chosen framework gives for free (with
the Laravel recommendation: Eloquent + SQLite). The demo's variable is
KurrentDB, not the read store; a second exotic store would dilute it.
