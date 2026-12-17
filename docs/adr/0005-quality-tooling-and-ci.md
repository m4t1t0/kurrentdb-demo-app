# Quality tooling: PHPStan, Rector, tests, CI — the kurrentdb-php bar, adapted

**Status: PROPOSED (revised 2026-12-17 after ADR-0002/0003 — pending the
owner's review)**

## Context

The owner asked for the demo to carry the same quality tooling as the
client repo ("like the other project"). The client repo's bar, restated
for an application (not a published package):

## The tooling set

- **PHPStan at level max** over all first-party code. No Generated-stub
  carve-out needed here (this repo generates no stubs). Symfony's own
  output (`var/`, the cache and logs) is outside the analysed paths; the
  framework bootstrap (`public/index.php`, `config/`) is analysed like any
  other first-party file.
- **Rector** as the architecture validator — dry-run in CI, any diff is a
  finding — with the same set shape as upstream: `DEAD_CODE`,
  `TYPE_DECLARATION`, and the version-driven set, run at
  `PhpVersion::PHP_85`. Upstream's `ReadOnlyClassRector` skip is a
  frozen-VO concern and does not apply here; per-property promotion is
  still the style this repo uses for its own value objects. The Symfony
  cache and `vendor/` are not in Rector's paths.
- **PHPUnit** for the application tests. The acceptance-test-first rule
  carries over where it translates: the adapter (ADR-0002) gets its
  behavior tests written against a real KurrentDB in Docker before the
  implementation is finished, mirroring the upstream contract-suite habit.
  The adapter suite covers all four `MessageRepository` methods
  (`persist`, `retrieveAll`, `retrieveAllAfterVersion`, `paginate`),
  including a `persist()` spanning two aggregates and the
  `WrongExpectedVersion` → `UnableToPersistMessages` mapping.
- **Worker-mode acceptance tests** (from ADR-0003): the demo runs on a
  long-lived worker, so two behaviours the upstream harness never
  exercised are tested explicitly — one client reused across many requests
  in a single FrankenPHP worker, and a clean worker shutdown that closes
  the client; plus the consumer's SIGTERM path (subscription `stop()`,
  then client `close()`).
- **docker-compose harness**: `frankenphp` (digest-pinned 8.5 image, the
  application runtime itself — not a separate CLI image like upstream) +
  `kurrentdb` (the same digest-pinned image and insecure-mode command the
  upstream harness uses) + `postgres` for the read model (ADR-0004,
  digest-pinned as well) + a Makefile in the upstream style
  (`up` / `install` / `test` / `stan` / `rector` / `down` / `reset` / `wipe`).
  `make wipe` clears KurrentDB only; `make reset` clears both stores.
  CI starts this same compose stack, so PostgreSQL needs no separate
  service definition there.
- **CI (GitHub Actions)**: single PHP leg (8.5 — the runtime pins it, no
  8.4 matrix leg), KurrentDB latest + previous LTS legs kept; images
  digest-pinned, actions pinned by SHA — the upstream CI's supply-chain
  discipline copied verbatim.
- **Process rules carried over**: Conventional Commits (scoped, one
  artifact type per commit), ADRs in `docs/adr/` for every "why", a
  glossary for this repo's language (message repository, aggregate,
  read model, worker).

## Consequences

The app skeleton (ADR-0003) must keep every first-party class clean at
PHPStan max from the first commit — generated/framework-scaffolding code
that cannot reach level max is moved or excluded explicitly in
`phpstan.neon.dist` with a comment saying why, never silently.
