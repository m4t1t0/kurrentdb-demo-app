# Repo identity, name, and relationship to kurrentdb-php

**Status: ACCEPTED (2026-12-17 — name decided: `kurrentdb-demo-app`)**

This repo is the demo layer the client product spec pointed at:
*"EventSauce/FrankenPHP demo app — DECIDED 2026-12-17: its own repository
(a separate `kurrentdb-demo` project, managed in its own session)"*
(`kurrentdb-php/docs/product-spec.md` §Test-project growth layers, and the
same decision restated in the handoff §6). Its purpose is the **end-user
consumability signal**: a real application installing
`m4t1t0/kurrentdb-client ^1.0` from Packagist and running on the runtime
PHP users actually deploy — FrankenPHP.

Open points this ADR settles (or proposes to settle):

## Repo name

The spec/handoff say `kurrentdb-demo`; the already-created local directory
(and this session's workspace) is `kurrentdb-demo-app`.

### Options considered

1. **`kurrentdb-demo-app`** — matches the existing local directory; "app"
   says what it is (an application, not just another example script).
   RENAMING COST: zero, the directory already exists.
2. **`kurrentdb-demo`** — matches the two references written into the
   client repo's spec/handoff today. Renaming the local directory is
   trivial; the two doc references would then already be correct.
3. `kurrentdb-frankenphp-demo` — most descriptive, longest, and the
   runtime is a detail that may change before the repo's purpose does.

### Recommendation

**Option 1 (`kurrentdb-demo-app`)** — the local directory exists, the name
is accurate, and the two `kurrentdb-demo` references in the client repo get
a one-word amendment if this ADR is accepted. Whichever name wins, the
client repo's spec/handoff references are updated in the same session so
the lineage stays traceable (CODING_STANDARDS rule 17 spirit, carried over).

**Accepted 2026-12-17** — `kurrentdb-demo-app` it is; the two references in
`kurrentdb-php/docs/product-spec.md` and `kurrentdb-php-client-handoff.md`
§6 were amended in the same session.

## Ownership, visibility, license

- Under the personal account (`m4t1t0`), same as the client repo — no org.
- **Public** — the whole point of the demo is the end-user signal; a
  private demo proves nothing to a Packagist consumer.
- **MIT**, matching the client code's license. No Apache-2.0 notice needed:
  this repo derives no protobuf stubs.

## Relationship to kurrentdb-php

- **Packagist only**: `composer require m4t1t0/kurrentdb-client ^1.0`.
  No path repositories, no monorepo shortcuts — that constraint IS the
  signal the in-repo `examples/quickstart.php` cannot give (spec wording).
- The demo repo never edits the client; bugs found here are fixed upstream
  and consumed by version bump.
- Conventional Commits, ADRs in `docs/adr/`, one artifact type per commit —
  the client repo's process rules carry over.
