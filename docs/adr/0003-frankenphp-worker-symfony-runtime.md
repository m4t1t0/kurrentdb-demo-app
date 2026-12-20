# FrankenPHP worker mode with a Symfony application skeleton

**Status: ACCEPTED (2026-12-17 — framework: Symfony, chosen by the owner).
The process-topology section follows from that choice plus upstream
ADR-0011 and is flagged for a glance when read.**

## Context

Already decided upstream (client spec, 2026-12-17) and not open here:

- **Plain FrankenPHP runtime** — the prebuilt `dunglas/frankenphp` image,
  no custom `xcaddy` builds (those stay gated behind the Go-extension
  variant, Implementation B, which this demo does not need).
- **PHP 8.5, worker mode.** Verified: FrankenPHP 1.14.x ships PHP 8.5
  variants (`1.14.0-php8.5-trixie` et al.), digest-pinned in compose.

What this ADR decides: the **application skeleton** the worker serves.
EventSauce is framework-agnostic; the choice is about the HTTP layer, the
DI container, and how visibly the EventSauce wiring is shown.

## Options considered

1. **Laravel 12 on Octane** — Octane is a first-party worker-mode
   integration and EventSauce has an official Laravel bridge
   (`eventsauce/laravel-eventsauce`). REJECTED by the owner in favour of
   option 2.
2. **Symfony on Symfony Runtime** — the Runtime Component supports
   FrankenPHP worker mode natively (from `symfony/runtime` 7.4 it detects
   worker mode on its own, so no extra runtime package is needed); the
   current Symfony 8.x line requires PHP ≥ 8.4, so PHP 8.5 is in range.
   EventSauce has no first-party Symfony bridge — the wiring is written in
   this repo. CHOSEN.
3. **Framework-less PSR-7 worker** — lightest, closest to the client
   repo's no-framework style, but it re-invents the scaffolding a demo
   app should have already solved. REJECTED.

## Decision

**Option 2 (Symfony).** The absence of an EventSauce bridge is an
advantage for a demo: every binding between the client, the adapter
(ADR-0002) and EventSauce is explicit in this repo's service
configuration, where a reader can see it, instead of hidden inside a
bridge package.

- **Skeleton**: the Symfony skeleton with attribute-routed controllers and
  a JSON API — no Twig, no front end. The exact Symfony version is fixed
  at scaffold time by the current 8.x release.
- **Worker mode**: `symfony/runtime`, relying on its worker-mode
  detection. If the installed version turns out to need
  `runtime/frankenphp-symfony` + `APP_RUNTIME`, that is recorded here.
- **Composer constraint**: `php: ^8.5` only — the FrankenPHP runtime pins
  it, and this is an application, not a distributed package. (The client
  keeps `^8.4 || ^8.5`; this repo does not need the second leg.)

## Process topology (derived — for a glance when read)

The client's `close()` is concrete-class surface and stops **every live
subscription that client created** (upstream ADR-0011). A long-running
worker therefore cannot share one client between request handling and a
subscription loop:

- **FrankenPHP web workers** — each worker process owns one
  `AmphpKurrentClient`, created on first use, reused across that worker's
  requests, and closed on worker shutdown.
- **Subscription consumer** — a separate process (a Symfony console
  command) with its **own** client instance, running the catch-up
  subscription that feeds the read model (ADR-0004). On SIGTERM it stops
  the subscription from inside the loop with the subscription's own
  `stop()`, then closes the client — the upstream rule that `close()` is
  never called from inside a consumption loop on the same fiber.

## Risk this demo exists to prove

Reusing a Revolt-based blocking client across many requests inside a
long-lived FrankenPHP worker is **not something the client repo has
tested** — its harness runs scripts and a test process. The demo treats
it as an assumption to verify with an acceptance test (ADR-0005): many
requests served by one worker, followed by a clean shutdown. If it fails,
the fallback is one client per request, and the finding is reported
upstream as a client issue.

## Consequences

- Long-running workers change the hygiene rules: no request-global state
  in the adapter or aggregates, explicit client shutdown, and the
  fresh-stream-name habit from the upstream standards carried over.
- `eventsauce/laravel-eventsauce` is not used; the adapter and its wiring
  are this repo's own code.

## Verified at step 0 (2026-12-20)

- Worker mode is selected by `SymfonyRuntime::getRunner()` when
  `$_SERVER['FRANKENPHP_WORKER']` is truthy — the first-party
  `FrankenPhpWorkerRunner` exists in `symfony/runtime` 8.2.1; the extra
  `runtime/frankenphp-symfony` package is not needed.
- The runner has **no app-level shutdown hook**. The topology section's
  shutdown story resolves as: web workers hold no subscriptions, so a hard
  process death (also at `worker_loop_max` restarts, default 500) is
  acceptable and the OS reaps their sockets; the consumer process gets its
  SIGTERM handling from `pcntl` (installable on the image, verified).
- `FRANKENPHP_RESET_KERNEL` (per-request kernel clone) must stay off —
  it would drop worker-scoped services such as the shared client.
- Versions resolved at probe time: `symfony/runtime 8.2.1`,
  `symfony/framework-bundle 8.2.2`, `doctrine/orm 3.8.0`,
  `doctrine/dbal 4.6.0`, `eventsauce/eventsauce 3.9.1`,
  `eventsauce/object-hydrator 1.8.0`, PHP 8.5.13 in the image.
