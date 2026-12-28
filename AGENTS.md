# AGENTS.md

This is a Symfony application. `composer.json` gives the versions of Symfony and
PHP. `symfony.lock` lists the recipes that ran. Check both before you assume
that a package is installed.

## Installing packages

Before writing infrastructure code or adding a third-party library, check
whether a Symfony component does the job: Lock, Cache, HttpClient, Mailer,
Messenger, Scheduler, RateLimiter, Workflow... Usually there is one, and
`composer require` installs it.

## Configuration

- Since Symfony 8.2, each component is configured at its own root key:
  `messenger:`, `cache:`, `mailer:`, `validation:`... not under `framework:` as
  in older versions.
- `config/reference.php` describes every option of the installed bundles, and
  `config/schema.json` is their JSON schema, which editors use and `lint:yaml`
  checks when `opis/json-schema` is installed. Both are regenerated when the
  container is rebuilt in debug mode. Read them instead of guessing an option.
- Prefer attributes to configuration files: `#[Route]`, `#[IsGranted]`,
  `#[AsCommand]`, `#[AsEventListener]`, `#[AsMessageHandler]`, `#[Autowire]`,
  `#[Target]`... Services are autowired and autoconfigured, so a service
  definition in YAML is the last resort.
- Map request data with `#[MapRequestPayload]` and `#[MapQueryString]` on the
  arguments of an action. These attributes deserialize and validate the data,
  unlike `json_decode()`.
- `.env` is committed and contains default values only. Secrets go in
  `.env.local`, which is ignored by git, or in the vault
  (`bin/console secrets:set`).

## Running the app

- If `compose.yaml` runs services (database, mailer...), run commands through
  the Symfony CLI: `symfony console ...`, `symfony php bin/phpunit`. The CLI
  exposes the env vars of the running containers, and `bin/console` alone
  doesn't see them. `symfony serve -d` starts a web server.
- There's no need to clear the cache in dev: the kernel rebuilds what changed.
- When something fails, read `var/log/dev.log` and the profiler (`/_profiler`
  lists the last requests) before changing code.
- Makers (`bin/console make:*`) ask for missing arguments, and a
  non-interactive shell then waits forever. Pass all the arguments, with
  `--no-interaction`.

## Tests

`symfony/test-pack` provides PHPUnit: run `php bin/phpunit`. Extend
`WebTestCase` to test HTTP requests and `KernelTestCase` to test services. These
helpers replace a lot of setup code:

- `$client->loginUser($user)` instead of submitting a login form;
- `MessengerAssertionsTrait`: a message sent to an async transport isn't handled
  during a test. Call `consumeQueuedMessages()` and check what the handler did,
  such as the email it sent, or the handler stays untested;
- `#[UseRecord]` to record HTTP exchanges once and replay them, instead of
  calling real APIs;
- `ClockSensitiveTrait::mockTime()` to control the time.

## Writing

These rules apply to comments, commit messages, docs and anything written for
the team:

- Write plain, factual English, because many readers aren't native speakers.
  Write one idea per sentence and use verbs in their everyday sense. Repeat the
  noun instead of using a pronoun that makes the reader look back.
- State facts, not how good they are. Avoid words like "robust", "seamless",
  "powerful" or "simply", exclamation marks and emoji.
- Start with what changes for the reader, then explain why. Don't repeat what
  the code or the diff already shows.
- Use commas, colons and parentheses, not em-dashes.
- A commit message says what changed in one line, plus a sentence or two when
  the reason isn't obvious.

## Code

- Write a comment only for what the code can't say, such as a reason, a
  reference to a spec or a non-obvious constraint. Don't narrate the code.
- Don't set an option to its default value. `config/reference.php` shows the
  defaults.
- Fix a bug by writing a test that reproduces it first.
- Keep the diff to what the task needs: no unrelated renames, reformatting or
  refactoring.

## When a package gets in the way

These rules apply to bugs, missing features, slow code paths and APIs that make
the app write boilerplate, in Symfony or in any other package:

- Before you write a workaround, check that the problem is real. Reproduce it in
  a few lines, compare the installed version with the latest release, and
  search the issues and pull requests of the project.
- For a performance issue, measure it first, with the profiler or a benchmark,
  and keep the numbers.
- Keep the workaround small. Link the workaround to the upstream issue or pull
  request in a comment, so that it can be removed after the fix is released.
- Offer to report it upstream. Draft the issue with the reproduction or the
  numbers, or a pull request with a test when the fix is clear. Ask before
  posting anything, since it is published under the name of the person you
  work for.
- Report security issues privately, as the security policy of the project says,
  never in a public issue. For Symfony, see
  https://symfony.com/doc/current/contributing/code/security.html.

## Look it up

Symfony's APIs change between versions, and what you remember may be outdated.
The application can tell what exists:

- `bin/console debug:autowiring <keyword>`: the services you can type-hint;
- `bin/console debug:autoconfiguration <keyword>`: the attributes and interfaces
  that make a class a command, a listener, a voter, a message handler...;
- `bin/console debug:config <root key>`: the configuration as resolved;
- `bin/console debug:router`, `debug:container --env-vars`, `debug:messenger`,
  `debug:event-dispatcher`...;
- `bin/console lint:container`, `lint:yaml config/`, `lint:twig templates/`: to
  catch errors before running;
- `vendor/symfony/<package>/CHANGELOG.md`: what each version added, deprecated
  or removed. Read the sections of the recent versions before you use a
  component;
- the source and the docblocks in `vendor/`;
- https://symfony.com/doc/current/, switched to the version of `composer.json`
  when it differs.

## This repo's additions (kurrentdb-demo-app specifics)

The sections above are the generic Symfony guidance the skeleton ships.
What follows is what makes THIS repo what it is. The project language is
in `GLOSSARY.md`; the five decisions are in `docs/adr/`; the build story
is in `docs/implementation-plan.md`.

### The two KurrentDB roles

- **Web workers** (FrankenPHP worker mode, `APP_ENV=dev` via
  `compose.override.yaml`) hold ONE `AmphpKurrentClient` per worker,
  created on first use and reused across requests. Never create a client
  per request; never hold a subscription in a web worker.
- **The projection consumer** (`php bin/console app:project:orders`) is a
  separate process with its own client and its own checkpoint. SIGTERM:
  call the subscription's `stop()` from inside the loop, then `close()`
  after the loop ends — never `close()` inside a consumption loop.

### The adapter's contract

`App\KurrentDb\KurrentDbMessageRepository` is the centerpiece. Its
contract lives in its docblock and is pinned by
`tests/KurrentDb/KurrentDbMessageRepositoryTest.php`:

- one stream per aggregate: `order-<uuid>`, prefix from the
  `$streamPrefixes` map in `config/services.yaml` (id class → prefix);
- EventSauce headers travel as JSON metadata, payloads as JSON data;
- versions are 1-based (EventSauce), revisions 0-based (KurrentDB): a
  batch starting at version v requires the stream at revision v − 2, or
  `NoStream` at v = 1;
- the EventSauce event id IS the KurrentDB event id (server dedupe makes
  retries idempotent — never regenerate ids per retry);
- `persist()` spanning several aggregates appends per stream and is NOT
  atomic across streams; the app only writes one aggregate per command.

### Event-type naming

Event types on the wire are short (`order_placed`, …) via the
`ExplicitlyMappedClassNameInflector` in `OrderRepository::inflector()`.
The mapped inflector must be passed to BOTH the repository (aggregate
type headers) AND an explicit `DefaultHeadersDecorator` (event type
headers) — the repository's implicit default decorator builds its own
stock inflector and ignores the custom one. The projector matches event
OBJECTS (decoded via `__event_class` metadata), never wire JSON keys
(those are snake_cased).

### Harness rules

- `make stan` and `make igor` clear the dev cache: they restart the app
  container afterwards, because the running worker keeps referencing
  generated container files the clear deletes. If you see "No routes
  found" for existing routes or missing `*Service.php` errors from the
  worker, restart it (`docker compose restart app`).
- Process children do NOT inherit PHPUnit's `<server>` env: pass
  `APP_ENV=test` explicitly (as the projection and API tests do).
- Two read-model databases are in play: the worker serves dev (`app`),
  the tests run in the test environment (`app_test`,
  `docker/initdb/01-app-test.sql`). CI migrates both.
- The projection flood: `$all` carries ~530 system-event positions per
  application event in this harness. Every `$all` read is filtered; never
  replay from the log start without the checkpoint.
- Recreating the KurrentDB container (port change, `make wipe`, config
  edits followed by `compose up`) RESETS THE LOG — the persisted
  checkpoints then point past the fresh log's head and the consumer
  silently skips every new event. Clear `projection_checkpoints` (and,
  for a clean manual test, `order_summaries`) in both databases when the
  log resets. `make wipe` does the KurrentDB part; postgres is manual.
- The first request after a worker restart may fail transiently (the
  client contract leaves retry policy to the caller). The demo does not
  retry.
