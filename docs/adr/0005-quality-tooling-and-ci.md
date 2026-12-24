# Quality tooling: PHPStan, Rector, tests, CI — the kurrentdb-php bar, adapted

**Status: ACCEPTED (2026-12-17, settled in the 2026-12-19 review)**

## Context

The owner asked for the demo to carry the same quality tooling as the
client repo ("like the other project"). That bar was set per decision, not
wholesale: this repo is an application running one pinned runtime, not a
published package, so several upstream rules adapt rather than copy.
Each decision area below is considered on its own.

## Options considered

### PHPStan

1. **Level max with the `phpstan/phpstan-symfony` extension** — the
   extension resolves container and service types, so the strictest tier
   is meaningful on a Symfony app. CHOSEN.
2. **Level max without the extension** — REJECTED: on controllers,
   services and `config/` it is noisy and shallow; "level max" would be
   partly theatre without container awareness.
3. **A lower level, as apps commonly run** — REJECTED: the owner asked for
   the upstream bar.

Symfony's own output (`var/`, cache, logs) stays outside the analysed
paths; the framework bootstrap (`public/index.php`, `config/`) is analysed
like any other first-party file. No Generated-stub carve-out is needed
(this repo generates no stubs).

### Rector

1. **The upstream validator shape** — dry-run in CI, any diff is a
   finding; `DEAD_CODE`, `TYPE_DECLARATION`, and the version-driven set at
   `PhpVersion::PHP_85`; the Symfony cache and `vendor/` excluded.
   CHOSEN.
2. **Upstream's `ReadOnlyClassRector` skip** — N/A here: it exists to
   protect frozen value objects (upstream CODING_STANDARDS rule 4); this
   repo freezes nothing, so class-level `readonly` is accepted (Rector
   applied it to the test fixtures in step 4). Upstream's per-property
   promotion style governs frozen VOs, not this repo.
3. **No Rector** — REJECTED: the owner named it explicitly as part of
   "like the other project".

### Test stack

1. **`symfony/test-pack` with the PHPUnit bridge** — the conventional
   setup for a Symfony application: framework-version deprecations are
   tracked; deprecations raised by first-party code fail the suite,
   framework-internal ones are tolerated. CHOSEN (decided 2026-12-19).
2. **Bare PHPUnit, as the client repo runs** — REJECTED: it misses the
   deprecation tracking that keeps a Symfony app honest across framework
   versions.

### Acceptance-test-first scope

1. **Strict for everything that touches the wire; skeleton built first,
   tested after** — the adapter (ADR-0002) gets its behavior tests written
   against a real KurrentDB in Docker before the implementation is
   finished, mirroring the upstream contract-suite habit; controllers,
   routes and wiring follow the normal build-then-test order. CHOSEN
   (decided 2026-12-19) — a deliberate, recorded departure from the
   upstream rule, which is test-first for every feature.
2. **Full test-first everywhere, as upstream** — REJECTED: the skeleton's
   shape is decided by the accepted ADRs; writing its tests first would
   test decisions already made, not behavior being designed.

The adapter suite covers all four `MessageRepository` methods (`persist`,
`retrieveAll`, `retrieveAllAfterVersion`, `paginate`), including a
`persist()` spanning two aggregates and the `WrongExpectedVersion` →
`UnableToPersistMessages` mapping.

### Worker-mode acceptance tests

Not an option but a necessity carried in from ADR-0003: the demo runs on a
long-lived worker, and two behaviours the upstream harness never exercised
get explicit tests — one client reused across many requests in a single
FrankenPHP worker, and a clean worker shutdown that closes the client;
plus the consumer's SIGTERM path (subscription `stop()`, then client
`close()`).

### Harness shape

1. **The FrankenPHP image as the application runtime itself** —
   `frankenphp` (digest-pinned 8.5 image) + `kurrentdb` (the same
   digest-pinned image and insecure-mode command the upstream harness
   uses) + `postgres` for the read model (ADR-0004, digest-pinned as
   well), all on the compose network. CHOSEN: the harness must exercise
   the real runtime (worker mode), not a parallel CLI image.
2. **Upstream's separate CLI image** — REJECTED: it would run the tests
   beside the runtime, never inside it, defeating the point of this repo.
3. **A Makefile in the upstream style** — CHOSEN:
   `up` / `install` / `test` / `stan` / `rector` / `down` / `reset` /
   `wipe`. `make wipe` clears KurrentDB only; `make reset` clears both
   stores. CI starts this same compose stack, so PostgreSQL needs no
   separate service definition there.

### CI matrix

1. **Single PHP 8.5 leg** — the FrankenPHP runtime pins PHP; no 8.4 leg
   exists for an application (the client keeps `^8.4 || ^8.5`; this repo
   does not need the second leg). KurrentDB latest + previous LTS legs
   kept; functional tests run per KurrentDB leg. Static analysis (PHPStan
   + Rector) runs once, not per leg — its findings do not depend on the
   server version. Images digest-pinned, actions pinned by SHA — the
   upstream CI's supply-chain discipline copied verbatim. CHOSEN.
2. **Upstream's full matrix (PHP 8.4/8.5 × two KurrentDB versions)** —
   REJECTED: the 8.4 half tests a runtime this app can never run on.

### Composer lock file

1. **`composer.lock` is committed** — this is an application: reproducible
   builds matter. CHOSEN.
2. **Ignored, as the client repo does** — REJECTED there and here: the
   client ships packages, where the lock is consumer-irrelevant; an app's
   lock is its deployment artifact.

### Process rules

**Carried over verbatim** (CHOSEN): Conventional Commits scoped with one
artifact type per commit, ADRs in `docs/adr/` for every "why", a glossary
for this repo's language (message repository, aggregate, read model,
worker). Relaxing them for a demo was considered and rejected — the demo's
process is itself part of the signal.

## Decision

The client repo's bar, adapted point by point: PHPStan level max **with**
the Symfony extension; Rector as the dry-run validator at PHP 8.5; the
Symfony test pack with the PHPUnit bridge; acceptance-test-first **scoped
to the adapter**; explicit worker-mode acceptance tests; the compose
harness runs the real FrankenPHP runtime with KurrentDB and PostgreSQL;
CI on one PHP 8.5 leg × two KurrentDB versions; `composer.lock` committed;
the upstream process rules carried over.

## Consequences

The app skeleton (ADR-0003) must keep every first-party class clean at
PHPStan max from the first commit — generated/framework-scaffolding code
that cannot reach level max is moved or excluded explicitly in
`phpstan.neon.dist` with a comment saying why, never silently.
