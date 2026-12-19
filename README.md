# kurrentdb-demo-app

A demo application for **KurrentDB** built on **FrankenPHP (PHP 8.5, worker
mode)** and **EventSauce**, consuming the published pure-PHP client
[`m4t1t0/kurrentdb-client`](https://packagist.org/packages/m4t1t0/kurrentdb-client)
from Packagist — the end-user consumability signal for the
[kurrentdb-php](https://github.com/m4t1t0/kurrentdb-php) client.

> 🚧 **Status: decisions made, implementation not started.** All five ADRs
> in [`docs/adr/`](docs/adr/) are accepted; the work is laid out in the
> [implementation plan](docs/implementation-plan.md):

| ADR | Decision | Status |
|---|---|---|
| [0001](docs/adr/0001-repo-identity-and-name.md) | repo name (`kurrentdb-demo-app` vs the spec's `kurrentdb-demo`), public + MIT | **accepted** (2026-12-17; client-repo spec/handoff references updated) |
| [0002](docs/adr/0002-eventsauce-centric-v1-scope.md) | EventSauce-centric v1 (a `KurrentDbMessageRepository` adapter), overriding the spec's "client-direct v1 / EventSauce v2" scoping | **accepted** (2026-12-17; client-repo spec/handoff scope amended) |
| [0003](docs/adr/0003-frankenphp-worker-symfony-runtime.md) | Symfony on Symfony Runtime as the app skeleton on FrankenPHP worker mode; separate client per web worker and per subscription consumer | **accepted** (2026-12-17; topology section flagged for a glance) |
| [0004](docs/adr/0004-demo-domain-and-flows.md) | the orders domain — command→events, replay read, read-model list (Doctrine + PostgreSQL), a separate projection consumer process | **accepted** (2026-12-17; projection scope settled when the consumer is built) |
| [0005](docs/adr/0005-quality-tooling-and-ci.md) | PHPStan max with the Symfony extension, Rector dry-run at PHP 8.5, Symfony test pack, test-first scoped to the adapter, worker-mode tests, digest-pinned compose + CI — the kurrentdb-php bar, adapted | **accepted** (2026-12-19) |

## Planned shape (per the ADRs)

```
composer require m4t1t0/kurrentdb-client ^1.0 eventsauce/eventsauce
runtime:  dunglas/frankenphp 1.14 (PHP 8.5, worker mode) — no custom xcaddy
storage:  one KurrentDB stream per aggregate, EventSauce MessageRepository
          adapter on the client's blocking surface
quality:  PHPStan (max) · Rector (PHP 8.5) · PHPUnit · GH Actions CI
```

## Background

The kurrentdb-php client repo decided on 2026-12-17 that its demo layer
becomes a separate repository — this one — after the client reached v1.0.0
with a frozen, tagged interface. Background lives there:
[product spec](https://github.com/m4t1t0/kurrentdb-php/blob/main/docs/product-spec.md)
(§Test-project growth layers),
[ADR-0001…0011](https://github.com/m4t1t0/kurrentdb-php/tree/main/docs/adr).
