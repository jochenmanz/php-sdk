# Glossary

The words that the code, the tests and the guides of this SDK use, each with one meaning. If you are new to Dapr, read
[Your first Dapr app](docs/getting-started.md) first; it explains the few words you need to start.

Terms of Dapr itself are listed only where this SDK narrows them or where two are easily confused. *Avoid* names words that we do
not use for the term.

## Words that need a qualifier

These words carry multiple meanings here. Qualify them whenever context does not make the meaning unambiguous.

| Word | Say instead |
| --- | --- |
| handler | **Building-block handler** (app calls sidecar), **Callback handler** (your code for one callback) or **App handler** (serves every callback) |
| subscription | **Topic subscription** or **Configuration subscription** |
| transaction | **State transaction** (one request) or **Transactional state** (an object that stages one) |
| concurrency | **Write concurrency** (ETags) or **Task** concurrency (fibers) |
| metadata | **Request metadata**, event metadata (headers arriving with a callback), or sidecar metadata (runtime info reported by the sidecar) |
| binding | **Input binding** or **Output binding** |
| client | the **Client** (this SDK's facade) or its **Transport**, which sends the requests |

## The two directions

**Sidecar**:
The Dapr process that runs next to the app. Every SDK operation is either a call to it or a response to it.
_Avoid_: Daemon, daprd, runtime (that is the **Actor runtime**), server

**App**:
The PHP application that uses the SDK. The sidecar knows it by its app ID.
_Avoid_: Service, consumer

**Building block**:
One capability of the **Sidecar**, such as state, pub/sub or jobs. Each has its own part of the **Client**.
_Avoid_: Module, feature, API

**Component**:
A configured backend behind a **Building block**, such as a Redis state store. The app addresses it by name.
_Avoid_: Driver, provider, plugin

**Client**:
The entry point for calls from the **App** to the **Sidecar**, grouped by **Building block**.
_Avoid_: Facade, connection

**Building-block handler**:
The part of the **Client** that serves one **Building block**, such as `StateHandler`.
_Avoid_: Service, manager, plain "handler"

**Transport**:
Carries a **Client** request to the **Sidecar** and returns the response. It is either **Polled** or blocking.
_Avoid_: HTTP client, driver

**Fake sidecar**:
An in-memory stand-in for the **Sidecar** in unit tests. It stores state and records published events.
_Avoid_: Mock, emulator

**Callback**:
An inbound request from the **Sidecar** to the **App**: a **Delivery**, an actor call, a **Job** trigger, an input
binding event, an invoked method, subscription discovery, or a health check.
_Avoid_: Webhook, hook, event

**App handler**:
The single PSR-15 handler that receives every **Callback** and routes it (`DaprAppHandler`).
_Avoid_: Router, kernel, server

**Callback handler**:
Application code registered for a topic, binding, job, or invoked method. The **App handler** dispatches to it.
_Avoid_: Listener, controller, subscriber, plain "handler"

**Host**:
The layer that translates an incoming HTTP request into a call to the **App handler**: plain PHP, Symfony, or Laravel.
_Avoid_: Server, framework (plain PHP is a host too)

**Bridge**:
Optional SDK code integrating with a framework, container, or event loop. The core never depends on a bridge.
_Avoid_: Adapter, plugin, integration

**App channel**:
The network connection the **Sidecar** uses to reach the **App**. Without one, no **Callbacks** can be delivered.

**Request metadata**:
Key/value pairs sent by the **App** for a **Component** to read, such as a TTL. Values are serialized as strings.
_Avoid_: Headers, options

## Messages and triggers

**Topic subscription**:
The declaration that this **App** wants the events of one topic, and where they are delivered. It is registered
with the builder, configured in the framework, or declared on the **App handler** as an attribute.
_Avoid_: Consumer, listener

**Delivery**:
A single **Callback** delivering topic events to the **App**. Deliveries are either single-event or bulk (containing one
**Bulk entry** per event).
_Avoid_: Message, push

**Bulk entry**:
One event inside a bulk **Delivery** or bulk publish request, with its own ID and outcome.
_Avoid_: Item, message

**Delivery status**:
The acknowledgment for one delivered event: success, retry, or drop. Dropped events are routed to the dead-letter
topic if configured.
_Avoid_: Ack, result

**Topic worker**:
The long-running process that receives **Deliveries** from the **Sidecar** over streams, so that the **App** needs no
**App channel**. It uses the same **Topic subscriptions** and handlers as HTTP callbacks.
_Avoid_: Consumer, listener

**Raw payload**:
Event data published without a CloudEvent envelope. The **Topic subscription** declares it; the SDK never guesses.

**Input binding**:
An outside system whose events reach the **App** as **Callbacks**.
_Avoid_: Trigger, source

**Output binding**:
An outside system the **App** calls through the **Sidecar**.
_Avoid_: Sink, connector

**Job**:
Work the **Sidecar** triggers on a schedule, addressed to the **App** by name. It belongs to no actor.
_Avoid_: Task (that is a **Task**), cron, reminder

**Configuration subscription**:
A **Sidecar** registration for changes to configuration keys. It persists until unsubscribed or until the sidecar
restarts, and can only be terminated using its subscription ID.
_Avoid_: Watch, stream

**Configuration worker**:
The long-running process that receives configuration changes from the **Sidecar** over a stream and applies them to
itself.
_Avoid_: Watcher, listener

**Workflow**:
A deterministic function whose execution history the **Sidecar** persists so it can resume after a crash. It
orchestrates control flow and delegates all side effects to **Activities**.
_Avoid_: Orchestrator, orchestration

**Activity**:
A single step of a **Workflow** that performs side effects. Activities are at-least-once and may execute more than once.
_Avoid_: Task (that is a **Task**), job, step

**Workflow worker**:
The long-running process that receives **Work items** from the **Sidecar**, executing them in-process or dispatching them
to the **App**'s web server.
_Avoid_: Task hub, runtime, host

**Workflow turn**:
One replay of a **Workflow instance** together with the events that arrived since the last one.
_Avoid_: Step, plain "turn" (that is an actor's **Turn**)

**Work item**:
A unit of work delivered by the **Sidecar** to a **Workflow worker**: either one **Workflow turn** or one **Activity**.
_Avoid_: Job, message

**Workflow instance**:
One execution of a **Workflow**. The **Client** starts, inspects, and controls it; a **Workflow worker** advances it.
_Avoid_: Run, execution, job

**Child workflow**:
A **Workflow instance** that another one starts and waits for. Its result or failure comes back to the parent.
_Avoid_: Sub-workflow, suborchestration

**Independent workflow**:
A **Workflow instance** that another one starts without waiting for it. Nothing comes back.
_Avoid_: Detached workflow (the protocol's word), background workflow

**Propagated history**:
The recorded steps of a **Workflow** that it shares with an **Activity** or **Child workflow** it calls, on request.
_Avoid_: Context, trace

**Workflow version**:
One of several implementations registered for a **Workflow**. A **Workflow instance** keeps the version it
started with until it continues as new.
_Avoid_: Release, revision

**Patch**:
A named change inside a **Workflow**. Each **Workflow instance** either takes it or stays on the old path until
it continues as new.
_Avoid_: Feature flag, migration

**Stalled**:
The status of a **Workflow instance** that waits until its **Workflow workers** are replaced, usually because they lack
its **Workflow version** or one of its **Patches**.
_Avoid_: Stuck, blocked, suspended (that is requested by a **Client**)

**Workflow tester**:
An in-memory stand-in for the **Sidecar** that runs **Workflows** in unit tests, where the test controls time and events.
_Avoid_: Workflow simulator, test host

## State

**State store**:
The **Component** that holds an app's keys and values.
_Avoid_: Database, cache

**State item**:
One key with its value and, when it was read, its **ETag**.
_Avoid_: Record, entry, row

**ETag**:
The store's version token for a stored value. A write carrying an ETag succeeds only if the value has not changed since
it was read.
_Avoid_: Version, revision

**Spent ETag**:
An **ETag** already consumed by a successful write. Because the store does not return a new ETag, the object must be
reloaded before the next conditional write.
_Avoid_: Stale ETag (a stale ETag lost a race to another writer), although the exception for this case is named
`StaleObjectEtags`

**Consistency level**:
The replication guarantee required before a write succeeds: eventual or strong.
_Avoid_: Consistency for both this and **Write concurrency**, though the `Consistency` enum pairs them

**Write concurrency**:
Conflict resolution when two writers update the same key: first-write rejects writes with a mismatched **ETag**, while
last-write overwrites unconditionally. A write with an **ETag** always uses first-write.
_Avoid_: Locking, plain "concurrency"

**Outbox**:
A **State store** that publishes an event for each upsert of a **State transaction**, once it is written.
_Avoid_: Queue

**State transaction**:
Several upserts and deletes sent as one request that the **State store** applies together or not at all.
_Avoid_: Batch, bulk save (those are not atomic)

**Transactional state**:
An object whose property writes are staged after it begins and leave as one **State transaction** when it commits.
_Avoid_: Unit of work, session

**Lock lease**:
A distributed lock held by one owner until it is released or its fixed time runs out. It cannot be extended.
_Avoid_: Mutex, session

## Actors

**Actor**:
An addressable object with its own state, named by an **Actor type** and an actor ID. It exists whether or not any
process has it in memory.
_Avoid_: Entity, object, service

**Actor type**:
The name the **Sidecar** knows a kind of **Actor** by. It is registered with a class but is not the class name.
_Avoid_: Class, dapr type

**Actor reference**:
The **Actor type** and actor ID that together address one **Actor**.
_Avoid_: Key, pointer

**Remote interface**:
The marked interface whose methods other apps and **Timers** may call on an **Actor**. Everything else is private to it.
_Avoid_: Contract, API

**Actor proxy**:
A stand-in that has an **Actor**'s interface and turns each method call into a remote call.
_Avoid_: Stub, actor client

**Actor worker**:
The long-running process that receives the calls for its **Actors** from the **Sidecar** over a stream, so that the **App**
needs no **App channel**. It passes them to the same **Actor runtime** as HTTP callbacks.
_Avoid_: Actor host, actor server

**Actor runtime**:
The part of the SDK that keeps **Activations** and runs **Turns** on them.
_Avoid_: Container, plain "runtime"

**Activation**:
The lifetime of one in-memory **Actor** instance within a process. An actor can have many activations over its lifetime;
each new activation loads state from the **Sidecar**.
_Avoid_: Session, instance (that is the PHP object of the activation)

**Turn**:
One execution running on an **Activation**: a method call, **Timer**, **Reminder**, or deactivation. State mutations
during a turn commit atomically when it returns and roll back if it throws.
_Avoid_: Request, invocation

**Nested turn**:
A **Turn** that enters an **Activation** while another turn is already running on it, via **Reentrancy**. Only the
outermost turn commits; if a nested turn throws, all uncommitted changes (including those of outer turns) roll back.
_Avoid_: Sub-call, child

**Reentrancy**:
Permission for a call chain already executing inside an **Actor** to invoke that actor again. The chain is identified by
its **Reentrancy token**.
_Avoid_: Recursion

**Reentrancy token**:
The correlation ID assigned by the **Sidecar** to a call chain and propagated with every actor call in that chain.
_Avoid_: Request ID, lock token

**Busy**:
The transient state of an **Actor** whose **Activation** is activating, committing, rolling back, clearing cache, or
evicting, preventing a new **Turn** from starting. The rejected call had no effect and may be retried.
_Avoid_: Locked, blocked

**Actor state**:
The keys an **Actor** owns, declared as the public properties of a state class. It belongs to that actor alone, not to a
**State store** key the app can address.
_Avoid_: Fields, state object

**Actor cache**:
Copies of **Actor state** kept for the length of an **Activation**. It is never the source of truth; clearing it loses
nothing.
_Avoid_: Store, storage

**Deactivation**:
The end of an **Activation** at the **Sidecar**'s request. The **Actor** and its state remain.
_Avoid_: Deletion, destruction, eviction

**Timer**:
A schedule that calls a method of an **Actor**'s **Remote interface**. The **Sidecar** that owns the actor keeps it in
memory, so it survives an idle **Deactivation**, but not a move of the actor to another host or a restart of the sidecar.
_Avoid_: Reminder, job, a workflow's timer

**Reminder**:
A schedule the **Sidecar** stores for an **Actor**. It survives restarts and moves of the actor, and
activates the actor when it fires.
_Avoid_: Timer, job

## Concurrent calls

**Task**:
One closure that runs in a **Group**, on its own fiber.
_Avoid_: Job, thread, coroutine, promise

**Group**:
The **Tasks** launched together by a single `Concurrent::all()` or `Concurrent::race()`. It completes once every started
task has finished.
_Avoid_: Batch, pool

**Suspend**:
To pause one **Task** at an I/O call so its siblings can proceed.
_Avoid_: Block, yield

**Block**:
To stall the entire process at a call, including all other **Tasks**.
_Avoid_: Suspend, wait (which leaves open which of the two is meant)

**Polled**:
A **Transport** whose in-flight calls the **Scheduler** can poll. Only polled transports **Suspend**; others **Block**.
_Avoid_: Async

**Scheduler**:
The per-process coordinator that polls in-flight calls and resumes **Tasks** waiting on them.
_Avoid_: Event loop (that is the **Host loop**), reactor

**Host loop**:
An external event loop (such as Amp, ReactPHP, or Swoole) that drives the **Scheduler** from its own timer.
_Avoid_: Scheduler

**Cancellation**:
Stopping sibling **Tasks** in a **Group** because another task failed or won a race. Cancelled tasks still run their
cleanup (`finally` blocks).
_Avoid_: Abort, kill, timeout
