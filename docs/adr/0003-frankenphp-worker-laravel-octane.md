# FrankenPHP worker mode with a Laravel + Octane application skeleton

**Status: PROPOSED (for discussion — 2026-12-17)**

## Context

Already decided upstream (client spec, 2026-12-17) and not open here:

- **Plain FrankenPHP runtime** — the prebuilt `dunglas/frankenphp` image,
  no custom `xcaddy` builds (those stay gated behind the Go-extension
  variant, Implementation B, which this demo does not need).
- **PHP 8.5, worker mode.** Verified: FrankenPHP 1.14.x ships PHP 8.5
  variants (`1.14.0-php8.5-trixie` et al.), digest-pinned in compose.

What is NOT decided upstream: the **application skeleton** the worker
serves. EventSauce is framework-agnostic; the choice is about the HTTP
layer and wiring.

## Options considered

1. **Laravel 12 on Octane (FrankenPHP)** — the best-documented worker-mode
   path in the PHP world (Octane's FrankenPHP integration is first-party);
   EventSauce has an official bridge (`eventsauce/laravel-eventsauce`)
   that removes the container/service wiring tedium; the largest end-user
   audience, which maximizes the demo's consumability signal.
2. **Symfony (Runtime + FrankenPHP)** — equally capable of worker mode;
   EventSauce wiring is manual (no official bridge); heavier to stand up
   for a demo, stronger for DI purists.
3. **Framework-less PSR-7 worker** (Slim or league/route on a hand-rolled
   worker loop) — lightest, closest to the client repo's no-framework
   style; but it re-invents the scaffolding a demo app is supposed to
   already have solved, and inventing a worker loop is exactly the kind of
   plumbing this demo should NOT be about.

## Recommendation

**Option 1 (Laravel + Octane).** Reasons, in order: EventSauce's official
Laravel bridge; Octane being the reference worker-mode integration for
FrankenPHP; audience reach. Symfony is the fallback if the owner prefers
it — nothing in the other ADRs depends on Laravel specifically except
`eventsauce/laravel-eventsauce`.

Notes that hold regardless of the winner:

- The client's blocking API is safe under worker mode (per-request fiber,
  see ADR-0002).
- The app's composer constraint is **`php: ^8.5` only** — the FrankenPHP
  runtime pins it, and this is an application, not a distributed package.
  (The client keeps `^8.4 || ^8.5`; this repo does not need the second leg.)
- Long-running workers change the hygiene rules: no static/request-global
  state leaks, explicit `close()` on the client handle (upstream ADR-0011)
  on worker shutdown, and every stream name/fresh-UUID habit from the
  upstream standards carries over.
