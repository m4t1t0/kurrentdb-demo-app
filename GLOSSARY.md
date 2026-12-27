# Orders

The demo's bounded context: an event-sourced order lifecycle whose events
live in **KurrentDB** and whose read state is projected into
**PostgreSQL**. Everything else (FrankenPHP, Symfony, the client
packages) is infrastructure carrying this language.

## Language

### The domain

**Order**:
The aggregate root. One **Order** owns exactly one **Order Stream** and
advances through the **Order Lifecycle**. A command touches exactly one
Order.
_Avoid_: purchase, cart, booking

**Order Lifecycle**:
The fixed state sequence draft → placed → paid → shipped → delivered.
Transitions that skip a step are rejected as an **Invalid Transition**.
_Avoid_: workflow, pipeline

**Invalid Transition**:
A command that the **Order**'s current lifecycle state forbids (e.g.
paying a delivered order). Surfaces as HTTP 422 — distinct from an
**Unknown Order**.
_Avoid_: illegal state, bad request

**Unknown Order**:
An order id with no events in the store. Event sourcing reconstitutes an
empty stream as a version-0 aggregate, so the application defines
"version 0" as not found. Surfaces as HTTP 404 — distinct from an
**Invalid Transition**.
_Avoid_: missing order, empty aggregate

**Order Event**:
One of `OrderPlaced`, `OrderPaid`, `OrderShipped`, `OrderDelivered` —
immutable facts, named in past tense. Carried as **Message**s.
_Avoid_: change, notification

**Command**:
An intent targeting one Order (`PlaceOrder`, `PayOrder`, `ShipOrder`,
`DeliverOrder`). A command raises zero or one **Order Event**.
_Avoid_: request, action, job

### Storage language

**Order Stream**:
The KurrentDB stream holding one Order's events, named
`order-<order-id>`. The aggregate and its stream are 1:1.
_Avoid_: order topic, event list

**Aggregate Version**:
The 1-based position of an event within an Order's history, carried in
the message headers. Contrast with the **Stream Revision**, which is
0-based — a batch starting at aggregate version *v* requires the stream
to be at revision *v − 2*.
_Avoid_: sequence number (unqualified)

**Stream Revision**:
The 0-based position KurrentDB assigns within a stream. The two numbering
schemes are the same thing offset by one; conflating them off-by-ones
every append.
_Avoid_: version (unqualified)

**Concurrency Conflict**:
A write rejected because the stream moved underneath it (the expected
state guard). Surfaces as HTTP 409; the caller decides whether to retry —
nothing retries automatically.
_Avoid_: race condition, lock failure

### Projection language

**Read Model**:
The PostgreSQL state queries read (`order_summaries`). Written only by
the **Projection Consumer**, never by the write path. `GET /orders`
serves it; `GET /orders/{id}` does not — that replays the **Order
Stream**.
_Avoid_: cache, view (unqualified), denormalization

**Projection Consumer**:
The long-running process that subscribes to KurrentDB, applies events to
the **Read Model**, and advances the **Checkpoint**. Separate process,
separate client — never inside a web worker.
_Avoid_: worker (unqualified), projector daemon

**Checkpoint**:
The `$all` commit position up to which the **Projection Consumer** has
processed events, persisted next to the **Read Model**. Resuming
re-delivers the checkpointed event; the state function is idempotent, so
that is harmless.
_Avoid_: offset (unqualified), cursor (unqualified)

**Projection Flood**:
The large volume of `$`-prefixed system events KurrentDB's projections
write between application events (measured: ~530 positions per
application event in the harness). It is why replays without a
**Checkpoint** are slow and why every `$all` read is filtered.
_Avoid_: noise, garbage events

### Process language

**Web Worker**:
A FrankenPHP worker thread serving HTTP requests. Holds no subscriptions;
its client is shared across requests on the same worker and dies with the
process.
_Avoid_: server, node (unqualified)

**Worker Reuse**:
The design assumption that one client instance safely serves many
sequential requests inside one **Web Worker**. Verified by the
worker-mode acceptance tests; the fallback (a client per request) is
deliberately NOT implemented.
_Avoid_: client pooling, connection sharing

## Cross-repo language

Terms defined by the kurrentdb-php client's own glossary —
**ResolvedEvent**, **ExpectedStreamState**, **Catch-up Subscription**,
**Position** — are used here as-is, not redefined.
