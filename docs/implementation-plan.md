# Implementation plan — kurrentdb-demo-app

**Status: proposed 2026-12-19.** Built from the five accepted ADRs
([0001](adr/0001-repo-identity-and-name.md) …
[0005](adr/0005-quality-tooling-and-ci.md)). Steps are ordered so each one
ends with a verifiable state; tasks are commit-sized, one artifact type per
commit (Conventional Commits, scoped).

## Ground rules (from the ADRs, apply throughout)

- The client comes from **Packagist only**: `m4t1t0/kurrentdb-client ^1.0`.
  No path repositories. Bugs found here are reported upstream and fixed
  there, then consumed by version bump.
- **Acceptance-test-first for the adapter** (ADR-0005): step 4's tests are
  written and seen failing before step 5 implements anything.
- **Every first-party class clean at PHPStan max** from its first commit;
  Rector dry-run produces no diff.
- **Images digest-pinned, actions pinned by SHA**, in compose and CI.
- **Fresh stream names per test** (upstream CODING_STANDARDS rule 15) so
  suites re-run against a live server without cleanup.

## Step 0 — Pre-flight verifications (no code committed)

Short probes; each answers a question the plan depends on. Results are
noted in the relevant ADR as a one-line amendment. **Ran 2026-12-20 —
conclusions at the end of this step.**

- [x] 0.1 Is `pdo_pgsql` present in the FrankenPHP PHP 8.5 image? If not,
      the app image needs a build step (ADR-0004 note).
- [x] 0.2 Does Symfony Runtime detect FrankenPHP worker mode on the
      installed version without `runtime/frankenphp-symfony`? (ADR-0003)
- [x] 0.3 Does the current Symfony 8.x release install on PHP 8.5 with
      Doctrine ORM + PostgreSQL? Record the resolved versions.
- [x] 0.4 Does EventSauce install on PHP 8.5, and can its
      `ObjectMapperPayloadSerializer` produce JSON for
      public-readonly-property events? Confirm the object-mapper package
      and that the JSON is what lands in the KurrentDB UI.
- [x] 0.5 Find a usable `PaginationCursor` implementation, or confirm the
      demo must write its own (it encodes a KurrentDB `Position`).
- [x] 0.6 Record the image digests: FrankenPHP PHP 8.5 and PostgreSQL;
      KurrentDB reuses the upstream harness digests (latest + LTS).

### Step 0 conclusions (verified 2026-12-20, arm64/Docker 29.8.2)

| Question | Answer |
|---|---|
| 0.1 PostgreSQL driver | **NOT in the image.** `php -m` shows PDO, `pdo_sqlite`, `posix`, OPcache — no `pgsql`/`pdo_pgsql`, **no `pcntl`**, and **no Composer**. The fix works: `install-php-extensions pdo_pgsql` (and `pcntl`) compiles cleanly on PHP 8.5.13 ZTS; Composer is copied from the `composer:2` image. Task 2.1 therefore builds: driver + `pcntl` + Composer + `git`/`unzip`. |
| 0.2 Runtime detection | `symfony/runtime` **8.2.1 ships `Runner/FrankenPhpWorkerRunner` first-party**. `SymfonyRuntime::getRunner()` selects it when `$_SERVER['FRANKENPHP_WORKER']` is truthy (FrankenPHP sets that env for its workers) — the extra `runtime/frankenphp-symfony` package is NOT needed. Worker restarts after `worker_loop_max` requests (**default 500**, or `FRANKENPHP_LOOP_MAX`). |
| 0.3 Symfony + Doctrine on PHP 8.5 | Installs cleanly: `symfony/framework-bundle 8.2.2`, `symfony/runtime 8.2.1`, `doctrine/orm 3.8.0`, `doctrine/dbal 4.6.0`, `doctrine-bundle 3.4.2`. (`symfony/skeleton:^8.3` does not exist yet — 8.2 is current; the runtime repo's `8.3` branch is unreleased.) Flex wants `driver: postgresql` + `server_version` in `doctrine.yaml`. |
| 0.4 EventSauce JSON | `eventsauce/eventsauce 3.9.1` + `eventsauce/object-hydrator 1.8.0` install on PHP 8.5. The `ObjectMapperPayloadSerializer` round-trips a public-readonly-property event through JSON (`{"order_id":"order-1","total":129,"items":["book-1"]}` — note the snake_cased keys). The adapter JSON-encodes `serializePayload()`'s array into `EventData::json()`. |
| 0.5 PaginationCursor | Core already ships one: `EventSauce\EventSourcing\OffsetCursor`. The adapter can wrap a KurrentDB `Position` in it (commit position as the offset); a dedicated `PositionCursor` stays a step-5 fallback if link pairing demands prepare-aware cursors. |
| 0.6 Digests | `dunglas/frankenphp:1.14.0-php8.5-trixie` → `sha256:b8e0919047838ea32771ef573d74df9a9128de1e908a999366e26c11bc6e7ba4` · `postgres:18-alpine` → `sha256:8b91ad9fee480dd9c050dd82285299bd6922db2a7cf19afb00fdb936ec561ce5` · `composer:2` → `sha256:8de2184c6de224f4689e8f80ed5f5edaf0030b6b8b7839a22a2bcb6722ac87d0` · KurrentDB reuses the upstream pins (`sha256:3be282a8…` latest, `sha256:3594acd9…` LTS). |

Two runtime findings recorded in ADR-0003: there is **no app-level shutdown
hook** in the worker runner (so web-worker `close()` stays best-effort —
they hold no subscriptions, and the consumer gets its SIGTERM handling
from an installable `pcntl`), and the `FRANKENPHP_RESET_KERNEL` option
must stay **off**: it clones the kernel per request and would drop
worker-scoped services such as our shared client.

**Done when:** every question has a recorded answer.

## Step 1 — Repository and Symfony skeleton

- [x] 1.1 Create the public repo `m4t1t0/kurrentdb-demo-app`, add the
      remote (ADR-0001).
- [x] 1.2 Add the MIT `LICENSE`, matching the client's copyright line.
- [x] 1.3 Scaffold the Symfony skeleton in a temporary directory and move
      it into the repo root, keeping `docs/`, `README.md` and `.gitignore`.
- [x] 1.4 `composer require` the runtime and app dependencies:
      `m4t1t0/kurrentdb-client`, `eventsauce/eventsauce`, the object
      mapper from 0.4, the Doctrine ORM pack with `pdo_pgsql` support.
- [x] 1.5 `composer require --dev` the tooling: `phpstan/phpstan`,
      `phpstan/phpstan-symfony`, `rector/rector`, `symfony/test-pack`.
- [x] 1.6 Commit `composer.lock` (ADR-0005) and push the first commit.

### Step 1 notes (2026-12-21)

- Repo created public at `github.com/m4t1t0/kurrentdb-demo-app`; pushed
  through `0769055`.
- The skeleton is **8.2.2** and now ships `compose.yaml` (a Doctrine
  postgres service), `compose.override.yaml`, `.env.dev`/`.env.test`,
  `phpunit.dist.xml`, `tests/bootstrap.php`, and an `AGENTS.md` — kept and
  extended later (plan step 10.3).
- Composer resolved: `php ^8.5` (per ADR-0003), Doctrine
  orm 3.8 / dbal 4.6 / bundle 3.4 / migrations-bundle 4.0,
  `eventsauce/eventsauce ^3.9` (object-hydrator comes as its dependency),
  `m4t1t0/kurrentdb-client ^1.0`, `phpunit ^13.5` via the test pack,
  phpstan 2.4 + phpstan-symfony 2.1, rector 2.9. The JSON payload mapper
  needs no separate require: object-hydrator ships inside
  `eventsauce/eventsauce`.
- Postgres bumped 16 → 18 (`.env` `serverVersion`, compose default) per
  ADR-0004. The digest pin lands in step 2 when the compose file is
  rewritten for the three-service harness.
- Smoke check: `composer validate` clean, `bin/console about` boots.

**Done when:** `composer install` succeeds and the skeleton answers a
request in the harness.

## Step 2 — Docker harness

- [x] 2.1 `Dockerfile` for the app: `FROM` the digest-pinned FrankenPHP
      PHP 8.5 image (digest recorded in step 0), then add what the base
      image lacks: `install-php-extensions pdo_pgsql pcntl`, Composer from
      the `composer:2` image, and `git`/`unzip`.
- [x] 2.2 `Caddyfile` with the worker-mode entry point.
- [x] 2.3 `docker-compose.yml`: `frankenphp` (app), `kurrentdb` (upstream's
      image, insecure mode, host-published on localhost only) and
      `postgres` (18-alpine, digest recorded in step 0; named volume, not
      published to the host).
- [x] 2.4 `.env.example` with the KurrentDB URI and database settings; no
      real credentials committed.
- [x] 2.5 `Makefile` in the upstream style: `up`, `install`, `test`,
      `stan`, `rector`, `down`, `reset` (both stores), `wipe` (KurrentDB
      only).

### Step 2 notes (2026-12-23)

- The stack is `compose.yaml` + `compose.override.yaml` (the Symfony 8.2
  convention and what the skeleton's doctrine recipe already shipped), not
  `docker-compose.yml` — the plan's naming follows the repo.
- **KurrentDB binds host port 2114**, not 2113: the client repo's harness
  stack owns 2113, and both can run side by side. Inside the network the
  app still talks to `kurrentdb:2113`.
- **This FrankenPHP image loads its config from `/etc/frankenphp/Caddyfile`**,
  not `/etc/caddy/` (older docs layout; the container log confirms it). The
  image default there is an auto-HTTPS `localhost` site — serving :80
  through it redirects every request to https://localhost with a 308. The
  Dockerfile therefore copies our Caddyfile into `/etc/frankenphp/`.
- Postgres 18 changed its layout: the volume mounts at
  `/var/lib/postgresql` (not `.../data`), per docker-library/postgres#37;
  the doctrine recipe's pre-18 path makes the container exit on boot.
- `compose.override.yaml` (dev) sets `APP_ENV=dev` for the app so caches
  rebuild while iterating; `compose.yaml` alone gives the prod-shaped demo
  (worker mode, APP_ENV=prod).
- Task 2.4 resolved differently than planned: Symfony's convention is a
  committed `.env` with default values only (AGENTS.md), and compose vars
  carry their own defaults — no `.env.example` is needed. Inside the
  network the app gets `DATABASE_URL` and `KURRENTDB_URI` from compose
  environment, which beat `.env`.
- **`igor-php`** (state-leak auditor for worker mode, recommended by the
  FrankenPHP docs) added as a dev dependency with a `make igor` target.
  Its deep audit needs `IgorPhpBundle` registered (config/bundles.php,
  dev-only) so the agent map is written during cache build — without it
  the audit refuses even with `--no-agent` (0.14.0 behavior). Empty
  skeleton audits clean: "compatible with Worker Mode".
- Smoke checks: app answers over HTTP through the worker
  (`worker_threads: 22` in the Caddy log), KurrentDB `/health/live` 204 on
  host port 2114, postgres accepting connections.

**Done when:** `make up` brings all three services healthy and the app
answers over HTTP.

## Step 3 — Quality gates and CI

- [x] 3.1 `phpstan.neon.dist`: level max, the Symfony extension, paths
      `src/`, `tests/`, `config/`, `public/index.php`; `var/` excluded.
- [x] 3.2 `rector.php`: `DEAD_CODE`, `TYPE_DECLARATION`, the version set
      at `PhpVersion::PHP_85`; paths `src/`, `tests/`, `config/`.
- [x] 3.3 PHPUnit config through the Symfony PHPUnit bridge; first-party
      deprecations fail the suite, framework-internal ones are tolerated.
- [x] 3.4 `.github/workflows/ci.yml`: compose stack as in CI, health waits
      for KurrentDB and PostgreSQL, static analysis once, tests on both
      KurrentDB legs (latest + LTS), actions pinned by SHA.
- [x] 3.5 Push and confirm CI is green on the empty skeleton.

### Step 3 notes (2026-12-23)

- **phpstan.neon.dist**: level max with the `phpstan/phpstan-symfony`
  extension (key is camelCase `containerXmlPath` in 2.1); `config/reference.php`
  excluded as container-generated. `make stan` warms the dev container
  first (`cache:clear --env=dev`) because the extension reads
  `var/cache/dev/App_KernelDevDebugContainer.xml`.
- Level max found two real findings in skeleton-shipped files; fixed, not
  excluded (ADR-0005 consequence): `public/index.php` narrows the runtime
  context (`is_string` + `filter_var`, since casting `mixed` is also
  rejected) and `tests/bootstrap.php` drops the `method_exists` guard on
  `Dotenv::bootEnv` (dotenv is installed; the guard is dead).
- **PHPUnit**: the skeleton's `phpunit.dist.xml` already implements the
  accepted policy (failOnDeprecation/Notice/Warning + `<source>` restricted
  to `src/`), so no config change was needed. The suite is empty for now —
  `php bin/phpunit` exits 0 with "No tests executed", which is the honest
  state until step 4's acceptance tests land (test-first: they will be
  seen failing there).
- **CI (`.github/workflows/ci.yml`)**: two jobs — `static` (phpstan +
  rector once) and `tests` (KurrentDB latest + LTS legs via the
  `KURRENTDB_IMAGE` compose variable, mirroring the upstream harness).
  Actions pinned by SHA. `make` targets are NOT called inside the app
  container in CI: they wrap `docker compose exec` and would need
  docker-in-docker — the underlying commands are called directly.
- **OOM finding on the runner**: the first workflow shape (composer
  install through `docker compose exec app` while the full stack was up)
  was SIGKILLed with exit 137 in every job, at inconsistent points.
  Composer now runs in a standalone quiet container
  (`docker run … kurrentdb-demo-app-app composer install`) before the
  stack starts, and a diagnostics step (free memory + docker disk) runs
  on failure. Green after the restructure: run 51311524463.

**Done when:** `make stan`, `make rector` and `make test` pass locally and
in CI.

## Step 4 — Adapter acceptance tests (written first)

All against the real KurrentDB in the harness. The class under test,
`KurrentDbMessageRepository`, does not exist yet, so the suite is seen
failing before step 5 begins.

- [x] 4.1 `persist()` of one aggregate's events creates one stream, with
      revisions 0..n−1 and one event per message.
- [x] 4.2 Headers survive the round trip: event id, event type, time of
      recording, aggregate root id, aggregate root type, aggregate version.
- [x] 4.3 Payloads are stored as JSON and deserialize back to the original
      event objects.
- [x] 4.4 A `persist()` against a stale version throws
      `UnableToPersistMessages`.
- [x] 4.5 A `persist()` spanning two aggregates writes two streams.
- [x] 4.6 Re-persisting the same event id does not duplicate the event.
- [x] 4.7 `retrieveAll()` returns the aggregate's messages in order.
- [x] 4.8 `retrieveAllAfterVersion()` returns only later versions.
- [x] 4.9 `paginate()` yields only this application's events (no
      `$`-prefixed streams) and resumes from a cursor.

### Step 4 notes (2026-12-24)

- Red run: 9 tests / 9 errors, all `Class "App\KurrentDb\KurrentDbMessageRepository"
  not found` — the suite is seen failing before any implementation
  (commit `726879d`). CI is red on main until step 5 turns the suite
  green, which is the designed ATDD trail.
- The test file's docblock pins the contract: stream naming
  `<aggregate-root-type>-<id>`, headers in JSON metadata, payload as JSON
  data, 1-based versions ↔ 0-based revisions (batch at version *v* appends
  against revision *v − 2* (its next revision is *v − 1*), or `NoStream`
  at *v* = 1), EventSauce event id
  = KurrentDB event id (idempotent retries), `WrongExpectedVersion` →
  `UnableToPersistMessages`, and the pagination cursor's offset IS the
  `$all` commit position (EventSauce `OffsetCursor` reused).
- Fixtures live in `tests/KurrentDb/Fixtures/` (`OrderId`,
  `OrderPlaced`, `OrderPaid` — public readonly properties, per ADR-0002
  decision B).
- Events carry **explicit `EVENT_ID` headers** in every fixture: the
  idempotency test pins that the adapter must honor an existing header
  rather than regenerate ids per call.
- The header round-trip test also pins that `DefaultHeadersDecorator`
  supplies only `EVENT_TYPE` + `TIME_OF_RECORDING` — `EVENT_ID` is the
  storage layer's job (the adapter's), matching EventSauce's contract.
- PHPStan's remaining findings are all cascades of the missing class
  (18 `class.notFound`, 12 `method.nonObject` + fallouts); they clear with
  step 5. Rector findings were real and applied: class-level `readonly`
  for the fixtures (ADR-0005 wording made decisive on this point).

**Done when:** the suite runs and fails only because the adapter is missing.

## Step 5 — Adapter implementation

- [x] 5.1 `KurrentDbMessageRepository` implementing EventSauce's
      `MessageRepository` (all four methods).
- [x] 5.2 A message codec: headers to and from the KurrentDB event
      metadata; the EventSauce event id passed as the KurrentDB event id.
- [x] 5.3 Stream naming from the aggregate root type and id.
- [x] 5.4 Expected-state mapping: version *v* appends against revision
      *v − 2* (its next revision is *v − 1*), or `NoStream` when *v* = 1;
      `WrongExpectedVersionException`
      becomes `UnableToPersistMessages`.
- [x] 5.5 Per-stream grouping for multi-aggregate `persist()`, in a
      deterministic order; a failure names the streams already written.
- [x] 5.6 The pagination cursor — core's `OffsetCursor` wrapping the
      commit position (a dedicated `PositionCursor` is the fallback if
      `$>` link pairing demands prepare-aware cursors) — with `$all`
      reading through a server-side filter.
- [x] 5.7 Service wiring in `config/services.yaml`: the client, the codec,
      the payload serializer, the adapter bound to `MessageRepository`.
- [x] 5.8 Step 4's suite green; `make stan` and `make rector` clean.

### Step 5 notes (2026-12-24)

**Green: 9 tests / 330 assertions.** PHPStan level max clean, Rector
clean, `igor-php` worker-mode audit clean. Commits `f74bd98` + `0231a5e`.

- **Contract correction (version mapping).** The server proved the first
  mapping wrong with `WrongExpectedVersionException (current=0,
  expected=1)`: KurrentDB's expected exact revision is the LAST EXISTING
  revision, so a batch starting at version *v* needs revision *v − 2*
  (next revision *v − 1*), not *v − 1* as ADR-0002 first said. ADR-0002
  corrected in place with a note.
- **`EventData::json()` takes metadata as an array** (it JSON-encodes
  internally) — the adapter passes the header map directly.
- **Stream prefixes are an explicit constructor map**
  (`$streamPrefixes`: id class → prefix). `retrieveAll`/
  `retrieveAllAfterVersion` receive only the id, so the prefix cannot
  come from the id alone; the map is the single source for stream naming
  and is wired in `config/services.yaml` (visible per ADR-0003). The
  reverse lookup rehydrates `Message::aggregateRootId()` objects on read.
- **The payload class travels in a dedicated metadata key**
  (`__event_class`, public const) — the `EVENT_TYPE` header alone does
  not resolve to an FQCN for hydration.
- **Pagination resume semantics discovered against the live server**:
  reading `$all` from `lastCommit + 1` is a server ERROR ("read past the
  end of the stream") when that position is past the log end. The
  cursor's offset is therefore the *next* position to process; the read
  resumes from *offset − 1* (inclusive — always a valid position) and
  skips events below the offset.
- **The read `limit` counts scanned events, not returned ones**: with
  `--run-projections=All` the log is flooded with `$`-events (the debug
  run showed ~1 app event per ~530 positions), so the acceptance test
  paginates with a generous page size (100) instead of walking page by
  page. Relevant to step 8: the projection consumer will see the same
  flood pattern on catch-up subscriptions.
- Wiring smoke check: `bin/console lint:container` passes; the `.env`
  default `KURRENTDB_URI` targets the harness's host port (2114) and is
  overridden by compose inside the network.

**Done when:** all adapter acceptance tests pass.

## Step 6 — Orders domain

Built first, tested after (ADR-0005's scope).

- [x] 6.1 `Order` aggregate root with a UUID id.
- [x] 6.2 Events with public readonly properties: `OrderPlaced`,
      `OrderPaid`, `OrderShipped`, `OrderDelivered`.
- [x] 6.3 Commands and handlers; each command touches exactly one order.
- [x] 6.4 `EventSourcedAggregateRootRepository` wiring on the adapter.
- [x] 6.5 Tests: the aggregate's state transitions, and a replay from
      KurrentDB equal to the original state.

### Step 6 notes (2026-12-24)

**Green: 23 tests / 562 assertions** (11 adapter + 12 domain: 7 pure
transition/reconstitution + 5 wire replay). PHPStan max, Rector, igor,
and `lint:container` all clean.

- **The adapter gained a contract item the domain forced out**:
  EventSauce's `reconstituteFromEvents()` seeds the replayed aggregate's
  version from `retrieveAll()`'s generator RETURN — which the adapter
  left null, so every reload-then-mutate would have appended with
  `NoStream` against a non-empty stream and failed. The adapter now
  returns the last aggregate version from both retrieve generators, with
  two new acceptance tests pinning it.
- Domain layout `src/Domain/Order/`: `Order` (aggregate,
  `@implements AggregateRoot<OrderId>`), `OrderId` (UUID wire form,
  `generate()` reuses the client's v4 generator), the four events with
  public readonly properties, `OrderStatus` enum
  (draft→placed→paid→shipped→delivered), `InvalidOrderTransition`
  (DomainException → HTTP 422), four commands, `OrderHandler`
  (application service; one command = one order), and `OrderRepository`
  (typed `EventSourcedAggregateRootRepository` subclass over the adapter).
- **Unknown orders are `OrderNotFound`, not InvalidOrderTransition**:
  EventSauce reconstitutes an empty stream as a version-0 draft instead
  of failing; the handler uses version 0 as the not-found discriminator
  (`OrderNotFound` → HTTP 404, distinct from the 422 transition guard).
  Pinned by a wire test.
- Stream prefixes are wired in `config/services.yaml`
  (`App\Domain\Order\OrderId: 'order'`).
- Rector note: its DEAD_CODE set removes the aggregate's dynamically
  dispatched `apply*` methods (static call-graph blindness) — skipped for
  `Order.php` with the reason in `rector.php`, and PHPStan ignores carry
  the same explanation at the methods.

**Done when:** an order can be placed, paid, shipped and delivered, and
replayed from its stream.

## Step 7 — HTTP API

- [x] 7.1 `POST /orders` — place an order.
- [x] 7.2 `POST /orders/{id}/pay`, `/ship`, `/deliver`.
- [x] 7.3 `GET /orders/{id}` — the order, reconstructed from its events.
- [x] 7.4 `GET /orders` — from the read model (step 8); returns an empty
      list until the projection has run.
- [x] 7.5 Error mapping: an unknown order to `404`, a concurrency conflict
      to `409`, invalid input to `422`.
- [x] 7.6 Functional tests for each endpoint through Symfony's test client.

### Step 7 notes (2026-12-24)

**Green: 29 tests / 959 assertions.** PHPStan max, Rector, igor, and
`lint:container` clean.

- Endpoints: `POST /orders` (201 + generated id), `POST /orders/{id}/pay|
  /ship|/deliver` (204), `GET /orders/{id}` (replay: id, status, total),
  `GET /orders` (empty list until step 8's projection). Route requirements
  (`[0-9a-fA-F-]{36}`) pin the id shape.
- Error mapping via an `ApiExceptionMapper` event listener
  (`#[AsEventListener(KernelEvents::EXCEPTION)]`): `OrderNotFound` → 404,
  `InvalidOrderTransition` → 422, `UnableToPersistMessages` with a
  `WrongExpectedVersion` underneath → 409 (concurrency), any other
  `UnableToPersistMessages` → 503 (transport). Everything else falls
  through to the framework.
- **Package additions**: `symfony/validator`, `symfony/serializer`,
  `symfony/property-access`, `symfony/property-info` — the bare serializer
  component has no property normalizer without the latter two
  (`MapRequestPayload` failed with "no supporting normalizer found" until
  they were installed). Commands carry their own validation constraints
  (`PlaceOrder::$total` positive; payload DTOs in
  `src/Controller/Payload/` for the pay/ship bodies).
- **HTTP semantics learned**: invalid JSON SYNTAX is 400 (Symfony's
  documented behavior for malformed request payloads); 422 is reserved
  for semantically invalid values. The test pins both.
- **igor baseline** (`igor-baseline.json`): the worker-mode audit flagged
  the adapter mutating its injected client and the client mutating
  `liveSubscriptions`/pool state — both are the ADR-0003 design (one
  long-lived client per worker, reused across requests, closed at
  shutdown). Baseline entries carry that reason and the ADR links.
- The `Kurrent\KurrentClientInterface` service alias was added — the
  interface autowire had no binding until a controller chain pulled the
  adapter in (the earlier `lint:container` pass did not exercise it).

**Done when:** every endpoint has a passing functional test against the
harness.

## Step 8 — Read model and projection consumer

- [x] 8.1 Decide the projection's subscription scope and record it in
      ADR-0004: `$all` with a stream-prefix filter (recommended), or one
      subscription per order stream.
- [x] 8.2 Doctrine entity and migration for the order summary table.
- [x] 8.3 The consumer as a console command with its own client, running
      the catch-up subscription and upserting the read model by event id.
- [x] 8.4 SIGTERM handling: stop the subscription from inside its loop,
      then close the client.
- [x] 8.5 Tests: events appended after the consumer starts appear in the
      read model; the SIGTERM path exits cleanly.

### Step 8 notes (2026-12-26)

**Green: 31 tests / 1812 assertions.** All gates clean (PHPStan max,
Rector, igor, `lint:container`).

- **Subscription scope DECIDED (ADR-0004)**: one `$all` catch-up
  subscription, server-side stream-prefix filter `order`. Recorded in the
  ADR; the command implements it.
- **The consumer has a persisted CHECKPOINT** (`projection_checkpoints`
  table, one row per projection): the `$all` commit position of the last
  processed event, written in the SAME Doctrine flush as the read-model
  change. First boot replays from the log start; every later boot resumes
  from the checkpoint (inclusive anchor — the re-delivered event is
  harmless, the state function is idempotent). This was forced by
  measurement: a from-start replay against the `$`-flood is far too slow
  to reach current events within the test window.
- **Event types on the wire were the inflected FQCN**
  (`app.domain.order.order_placed`): EventSauce's default decorator
  derives `EVENT_TYPE` from the payload class. Fixed by wiring an
  `ExplicitlyMappedClassNameInflector` (`order`, `order_placed`, …) into
  the order repository — passed to BOTH the repository (aggregate type)
  AND an explicit `DefaultHeadersDecorator` (event type): the repository's
  implicit default decorator builds its own stock inflector and ignores
  the custom one. The projector now decodes events through the EventSauce
  codec (`__event_class` metadata + hydrator) and matches event OBJECTS,
  not wire keys.
- **The live-write test subscribes with `fromEnd: true`**: a from-start
  replay starves a delayed write fiber (the pump drains the buffered
  backlog continuously and the timer never fires). History replay is
  covered by the consumer test.
- **The consumer child runs with explicit `APP_ENV=test`**:
  PHPUnit's `<server>` env does NOT propagate to grandchildren, so the
  child booted `.env`'s dev environment and wrote rows into the `app`
  database while the test read `app_test` (empty). Both Process children
  (migration + consumer) get `setEnv(['APP_ENV' => 'test', ...])`.
  `docker/initdb/01-app-test.sql` creates the test read model at first
  postgres initialization; `make migrate` covers the dev database.
- `GET /orders` now serves the read model (id, status, total, version).
- The command types the client CONCRETELY (AmphpKurrentClient): it needs
  the `CatchupSubscribable` capability and `close()`, neither of which is
  on the frozen interface.

**Done when:** `GET /orders` reflects appended events without a restart of
the web worker.

## Step 9 — Worker-mode acceptance tests (ADR-0003)

- [x] 9.1 One client reused across many requests inside a single FrankenPHP
      worker.
- [x] 9.2 A clean worker shutdown that closes the client; find the
      shutdown hook the installed Runtime offers, or register one.
- [x] 9.3 If 9.1 or 9.2 fails: switch to one client per request, record it
      in ADR-0003, and report the finding to the client repo.

### Step 9 notes (2026-12-27)

**Verdict: the shared-client design HOLDS — no fallback needed.**
`tests/WorkerMode/WorkerModeTest.php` goes through the REAL FrankenPHP
worker over HTTP (Symfony's test client would bypass the worker and test
nothing): 20 place+replay-read pairs through the shared worker-scoped
client, plus a mixed burst (list + write + pay + read), all green —
**33 tests / 2354 assertions** total, all gates clean.

- The test uses PHP streams against `localhost:80` inside the container
  (curl is not part of the runtime image) and PHP 8.5's
  `http_get_last_response_headers()` (the local `$http_response_header`
  is deprecated in 8.5, and the PHPUnit bridge fails first-party
  deprecations).
- **9.2's conclusion** (already verified at step 0): symfony/runtime 8.2's
  `FrankenPhpWorkerRunner` offers NO app-level shutdown hook — web-worker
  shutdown is process death, acceptable because web workers hold no
  subscriptions (ADR-0003's topology). The deterministic close() path IS
  tested on the consumer side (step 8's SIGTERM test: subscription
  stop() → client close() → exit 0).
- **Harness lesson: restarting the app worker after `cache:clear` is
  mandatory** — the long-lived worker keeps referencing generated
  container files that the clear deletes (symptoms: "No routes found" for
  existing routes, missing `*Service.php` in var/cache). `make stan` and
  `make igor` now restart the app container after their dev-cache clears.
- **Cold-start 503 — DIAGNOSED and worked around** (was an intermittent
  suite-killer): after ~60–70s idle, KurrentDB closes the pooled HTTP/2
  connection with a **GOAWAY** (error code 2, empty message); the
  client's next exchange reuses the dead pooled socket and fails
  (`SocketException: Received GOAWAY` → `ServiceUnavailableException` →
  the mapper's 503). The second exchange succeeds on a fresh connection.
  The worker test retries ONCE on 503 — the caller-side retry the client
  contract sanctions — with the reason and the upstream issue draft
  (`docs/upstream/goaway-idle-connections.md`) linked in the test
  docblock. **The draft is NOT posted**: it goes out under the owner's
  name and needs their approval (repo rule).
- **The worker test caught a real CI gap**: fresh CI volumes migrated
  only the test database (`app_test`), while the worker serves the dev
  `app` database — `GET /orders` 500'd through the worker in CI (and
  passed locally only because `make migrate` had run long ago). CI now
  migrates BOTH databases; this is precisely the class of
  deployment-vs-test mismatch the worker-level tests exist to catch.

**Done when:** the tests pass, or the fallback is applied and recorded.

## Step 10 — Documentation

- [x] 10.1 README: what the demo shows, how to run it, how it is wired,
      and the non-atomic multi-aggregate `persist()` warning in a visible
      place.
- [x] 10.2 `GLOSSARY.md` for this repo's language.
- [x] 10.3 `AGENTS.md` mapping the repo, in the client repo's style.
- [x] 10.4 Bring every ADR up to date with what the build found (the
      notes from step 0, ADR-0003, ADR-0004, ADR-0005).

### Step 10 notes (2026-12-27)

- **README** rewritten: what the demo shows (the adapter, the worker, the
  consumer, the quality bar), a copy-paste run guide over the real HTTP
  surface, the wiring diagram, the error semantics, the non-atomic
  multi-aggregate warning in a ⚠ section of its own, plus the cold-start
  503 note. Documentation map links plan, ADRs, glossary, AGENTS.md and
  the upstream client repo.
- **GLOSSARY.md** created (single bounded context, per the
  domain-modeling format): the domain language (Order, Order Lifecycle,
  Invalid Transition vs Unknown Order — the 404/422 pair —, Order Event,
  Command), the storage language (Order Stream, Aggregate Version vs
  Stream Revision — the off-by-one trap —, Concurrency Conflict), the
  projection language (Read Model, Projection Consumer, Checkpoint,
  Projection Flood) and the process language (Web Worker, Worker Reuse).
  Implementation details deliberately excluded; client-side terms are
  cross-referenced to the upstream glossary, not redefined.
- **AGENTS.md** extended (the skeleton ships a generic Symfony guide):
  the two KurrentDB roles, the adapter's contract summary, event-type
  naming rules (the double-inflector trap), and the harness rules
  (restart-after-cache-clear, child env, two read-model databases, the
  flood, the cold-start 503).
- **ADR housekeeping**: all five ADRs already carry their accepted
  statuses and Verified/step-0 sections; the build findings landed in
  ADR-0002 (serialization, cursor, event-id passthrough), ADR-0003
  (worker topology verification), ADR-0004 (subscription scope decided)
  and ADR-0005 (readonly style) as they were discovered — nothing left to
  backfill.

**Done when:** a new reader can run the demo from the README alone.

## Step 11 — Finish

- [x] 11.1 Push the client repo's two local commits (the demo-repo rename
      and the scope amendment), if the owner has not done so.
- [x] 11.2 Link this repo from the client repo's README and quickstart
      section.
- [x] 11.3 Tag `v1.0.0`.

### Step 11 notes (2026-12-28)

- The client repo was already in sync (the earlier docs commits were
  pushed; its recent commits are the owner's skill installations) —
  11.1 required nothing.
- The client repo's README gained a **"The consumer app"** subsection
  under Quickstart demo pointing at
  `github.com/m4t1t0/kurrentdb-demo-app`, and the product spec's
  Test-project growth layers now record **Shipped: v1.0.0 on
  2026-12-28** with the test/gate/CI summary (commit `7f855d7`).
- This repo is tagged **`v1.0.0`** (annotated: the adapter, worker-mode
  API, checkpointed projection consumer; 33 tests, all gates, CI on
  KurrentDB latest + LTS).

**The build is complete.** Final state: 33 tests / 2500+ assertions,
PHPStan level max, Rector, igor worker-mode audit, container lint — all
green locally and in CI on KurrentDB latest + LTS; the demo consumes the
published `m4t1t0/kurrentdb-client` v1.0.0 from Packagist only.

## Out of scope (per the ADRs)

- A published Composer package for the adapter (ADR-0002, later decision).
- Ecotone or prooph adapters; an async EventSauce consumer.
- A raw-client endpoint mirroring the upstream quickstart.
- Any custom `xcaddy` build or Go extension.

## Risks

| Risk | Where it is handled |
|---|---|
| The client misbehaves when reused across requests in a worker | Step 9; fallback is one client per request |
| FrankenPHP image lacks the PostgreSQL driver | Step 0.1; the app image gets a build step |
| Symfony Runtime needs the extra FrankenPHP package | Step 0.2; recorded in ADR-0003 |
| EventSauce's JSON serialization does not fit public-readonly events | Step 0.4; a small custom payload serializer is the fallback |
| No reusable `PaginationCursor` exists | Step 0.5; the demo writes its own |
