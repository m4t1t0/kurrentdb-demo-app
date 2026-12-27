# kurrentdb-demo-app

A demo application for **KurrentDB** built on **FrankenPHP (PHP 8.5,
worker mode)** and **EventSauce**, consuming the published pure-PHP client
[`m4t1t0/kurrentdb-client`](https://packagist.org/packages/m4t1t0/kurrentdb-client)
from Packagist — the end-user consumability signal for the
[kurrentdb-php](https://github.com/m4t1t0/kurrentdb-php) client.

The domain is deliberately boring: an **order lifecycle**
(placed → paid → shipped → delivered) event-sourced into KurrentDB, with a
projected read model in PostgreSQL. The interesting part is the wiring,
and all of it is visible in this repo.

## What the demo shows

- **EventSauce on KurrentDB** — a `MessageRepository` implementation
  (`src/KurrentDb/KurrentDbMessageRepository.php`) mapping EventSauce
  messages onto KurrentDB streams: one stream per aggregate
  (`order-<uuid>`), EventSauce headers as JSON metadata, payloads as JSON
  data, the EventSauce event id AS the KurrentDB event id (server-side
  dedupe makes retries idempotent), and EventSauce's 1-based aggregate
  versions mapped onto KurrentDB's 0-based revisions.
- **A real worker, not a script** — the web tier runs in FrankenPHP
  worker mode; one client instance is shared across that worker's
  requests (verified by `tests/WorkerMode/WorkerModeTest.php`, which
  speaks real HTTP to the worker).
- **A checkpointed projection consumer** (`app:project:orders`) — a
  separate process with its own client, subscribing to `$all` with a
  server-side stream filter, maintaining the PostgreSQL read model, and
  persisting its position so a restart never replays the whole log.
- **The full quality bar of the client repo** — PHPStan level max (with
  the Symfony extension), Rector, the Symfony test pack, acceptance
  tests against a real KurrentDB, and CI with KurrentDB latest + LTS.

## Run it

```sh
git clone git@github.com:m4t1t0/kurrentdb-demo-app.git
cd kurrentdb-demo-app
docker compose up -d --build   # frankenphp + kurrentdb + postgres
make install                   # composer install in the app container
make migrate                   # read-model schema
```

Then exercise the lifecycle over HTTP:

```sh
curl -s -X POST localhost:8080/orders -H 'Content-Type: application/json' -d '{"total": 129.0}'
# → {"orderId":"…"}

curl -s -X POST localhost:8080/orders/<id>/pay  -H 'Content-Type: application/json' -d '{"method":"card"}'
curl -s -X POST localhost:8080/orders/<id>/ship -H 'Content-Type: application/json' -d '{"carrier":"post"}'
curl -s -X POST localhost:8080/orders/<id>/deliver

curl -s localhost:8080/orders/<id>   # replayed from the order's stream
curl -s localhost:8080/orders        # from the read model
```

The projection consumer feeds `GET /orders`:

```sh
docker compose exec app php bin/console app:project:orders
# ctrl-c / SIGTERM: stops the subscription, closes the client, exits 0
```

Make targets: `up` `install` `test` `stan` `rector` `igor` `migrate`
`down` `reset` (wipes both stores) `wipe` (KurrentDB only) `logs`.

## How it is wired

```
HTTP request → FrankenPHP worker (one thread, one shared client)
             → controller → OrderHandler
             → EventSauce Order aggregate
             → KurrentDbMessageRepository      ← the adapter, the centerpiece
             → m4t1t0/kurrentdb-client (Packagist, blocking surface)
             → KurrentDB (one stream per order)

app:project:orders → catch-up subscription ($all, filter: order-*)
                   → OrderProjector → PostgreSQL read model
                   → GET /orders
```

Every binding is explicit in `config/services.yaml` — the client, the
stream-prefix map, the adapter. There is no bridge package to hide behind:
this wiring IS the demo's content.

Error semantics: an **unknown order** is 404, an **invalid lifecycle
transition** is 422, a **concurrency conflict** (the stream moved
underneath a write) is 409, a KurrentDB transport failure is 503.

## ⚠ Multi-aggregate writes are not atomic

EventSauce's `MessageRepository::persist()` accepts messages for several
aggregates in one call, and the adapter groups them per stream and appends
each stream separately — KurrentDB has no cross-stream transaction. If the
second append fails, the first stream's events are already committed (the
exception names the streams that landed). This application only ever
writes one aggregate per command; if you adapt this code, either keep that
discipline or handle the partial-write case explicitly.
(ADR-0002, decision A.)

Also worth knowing: **the first request after a worker restart may fail
transiently** (the client contract leaves retry policy to the caller —
this demo does not retry).

## Documentation map

| Read | For |
|---|---|
| [`docs/implementation-plan.md`](docs/implementation-plan.md) | the build plan, step by step, with every finding |
| [`docs/adr/`](docs/adr/) | the five decisions behind the demo (identity, EventSauce scope, Symfony worker topology, domain flows, quality bar) |
| [`GLOSSARY.md`](GLOSSARY.md) | this repo's language — orders, streams, checkpoints, workers |
| [`AGENTS.md`](AGENTS.md) | repo guidance for coding agents |
| upstream: [kurrentdb-php](https://github.com/m4t1t0/kurrentdb-php) | the client this demo consumes: product spec, ADRs, handoff |

## License

MIT, matching the client repo.
