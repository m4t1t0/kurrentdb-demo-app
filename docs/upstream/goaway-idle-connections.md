# Upstream issue draft: idle pooled connections fail their next exchange (GOAWAY)

**Status: draft — do NOT post without the owner's approval** (it goes out
under the owner's name, per the repo's upstream-engagement rules).

**Repo:** m4t1t0/kurrentdb-demo-app (the consumer app built on
`m4t1t0/kurrentdb-client` v1.0.0)

## Summary

When a pooled HTTP/2 connection to KurrentDB sits idle for ~60–70s, the
server closes it with a GOAWAY frame (error code 2 = INTERNAL_ERROR,
empty message). The client's NEXT exchange reuses that pooled socket and
fails immediately with:

```
Kurrent\Exception\ServiceUnavailableException
  previous: Amp\Http\Client\SocketException
    "Received GOAWAY frame on '192.168.107.4:51508' from '192.168.107.2:2113' with error code 2 and message ''"
```

The second exchange (a moment later) succeeds on a fresh connection. So
the failure is transient, but it surfaces to the caller as a 503-worthy
error on the first request after an idle period — in the demo, the first
request after a worker restart or after any idle window.

## Minimal reproduction (PHP 8.5.13, kurrentdb-client v1.0.0, KurrentDB
digest `3be282a8…`, both in one docker-compose network)

```php
$c = new AmphpKurrentClient('kurrentdb://kurrentdb:2113?Tls=false');
$c->append($stream, [EventData::json('warmup', [])], ExpectedStreamState::NoStream); // OK
sleep(70);                                                                          // server reaps the idle connection
$c->append($stream, [EventData::json('after-idle', [])], ExpectedStreamState::Any);
// → ServiceUnavailableException / Amp SocketException: Received GOAWAY …
```

## What we expected

Either the pool stops handing out a connection that has received GOAWAY,
or the in-flight exchange that lands on such a socket is retried once on
a fresh connection (idempotent appends make this safe; the server
deduplicates by event id).

## Workaround in the consumer app (documented, not hidden)

A single caller-side retry on `ServiceUnavailableException` around
worker-served requests — the retry policy is the caller's per the client
contract; we'd rather not need it.
