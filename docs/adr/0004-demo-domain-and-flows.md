# Demo domain and flows: the orders lifecycle

**Status: ACCEPTED (2026-12-17) with the owner's amendment: read-model
storage is Doctrine ORM + PostgreSQL. The projection-scope point at the
end stays open until the consumer is built.**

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

Deliberately boring: **Doctrine ORM + PostgreSQL** (owner's choice,
2026-12-17 — replacing the SQLite first proposed). Doctrine is what the
Symfony skeleton provides; PostgreSQL is a real server-backed database,
so the read model sits behind the same kind of network boundary as
KurrentDB itself. The demo's variable stays KurrentDB: the read model uses
one plain table and no PostgreSQL-specific features.

What this adds to the harness (ADR-0005): a `postgres` service on the
compose network, digest-pinned like the other images, with a named volume
that `make reset` wipes along with the KurrentDB data. It is not published
to the host by default.

**Verified at step 0 (2026-12-20)**: the read store is
`postgres:18-alpine` (digest recorded in the implementation plan's step 0
conclusions), reached through `doctrine/orm 3.8.0` + `doctrine/dbal 4.6.0`
on PHP 8.5. The FrankenPHP base image does NOT ship the PostgreSQL driver
— the app image installs it via `install-php-extensions pdo_pgsql`
(verified working).

## Decided (2026-12-26, closing the open point)

**Projection scope of the subscription: one `$all` catch-up subscription
with a server-side stream-prefix filter (`order`), DECIDED.** One
subscription covers every order — the realistic projection shape; per-
order subscriptions would need one subscription per order and defeat the
catch-up model. The prefix `order` matches the `order-<uuid>` stream
naming; `$`-prefixed system streams never match it. Recorded from the
consumer build: `app:project:orders` (plan step 8).
