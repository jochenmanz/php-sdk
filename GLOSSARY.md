# Dapr PHP SDK

The SDK is the PHP side of a Dapr app. It calls the sidecar, answers the sidecar's calls and hosts actors. This glossary
fixes the words that code, tests and docs use for those jobs. Dapr's own terms keep Dapr's meaning; they are listed where
the SDK narrows them or where two of them are easy to mix up.

## Words that need a qualifier

These words mean several things here. Never use them alone when the context does not settle which one is meant.

| Word | Say instead |
| --- | --- |
| handler | **Building-block handler** (app calls sidecar), **Callback handler** (your code for one callback) or **App handler** (serves every callback) |
| subscription | **Topic subscription** or **Configuration subscription** |
| transaction | **State transaction** (one request) or **Transactional state** (an object that stages one) |
| concurrency | **Write concurrency** (ETags) or **Task** concurrency (fibers) |
| metadata | **Request metadata**, event metadata (headers that arrive with a callback) or sidecar metadata (what the sidecar reports about itself) |
| binding | **Input binding** or **Output binding** |
| client | the **Client** (this SDK's facade) or the Guzzle client under its **Transport** |

## The two directions

**Sidecar**:
The Dapr process that runs next to the app. Everything the SDK does is a call to it or an answer to it.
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
What carries a request of the **Client** to the **Sidecar** and brings back the response. It is **Polled** or not.
_Avoid_: HTTP client, driver

**Fake sidecar**:
The in-memory stand-in for the **Sidecar** in an app's unit tests. It keeps state and records published events.
_Avoid_: Mock, emulator

**Callback**:
A request the **Sidecar** makes to the **App**: a **Delivery**, an actor call, a **Job** trigger, an input event, an
invoked method, discovery or health.
_Avoid_: Webhook, hook, event

**App handler**:
The one object that receives every **Callback** and routes it (`DaprAppHandler`).
_Avoid_: Router, kernel, server

**Callback handler**:
Application code registered for one topic, binding, job or invoked method. The **App handler** calls it.
_Avoid_: Listener, controller, subscriber, plain "handler"

**Host**:
What turns a web request into a call of the **App handler**: plain PHP, Symfony or Laravel.
_Avoid_: Server, framework (plain PHP is a host too)

**Bridge**:
SDK code that connects it to one framework, container or event loop. The core never depends on a bridge.
_Avoid_: Adapter, plugin, integration

**App channel**:
The connection over which the **Sidecar** reaches the **App**. Without one there are no **Callbacks**.

**Request metadata**:
Name and value pairs the **App** sends along for the **Component** to read, such as a time to live. Values travel as text.
_Avoid_: Headers, options

## Messages and triggers

**Topic subscription**:
The declaration that this **App** wants the events of one topic, and where they are delivered. It is registered
with the builder, configured in the framework, or declared on the **App handler** as an attribute.
_Avoid_: Consumer, listener

**Delivery**:
One **Callback** that hands events of a topic to the **App**. It is single, or bulk with one **Bulk entry** per event.
_Avoid_: Message, push

**Bulk entry**:
One event inside a bulk **Delivery** or a bulk publish, with its own ID and its own outcome.
_Avoid_: Item, message

**Delivery status**:
The answer for one delivered event: success, retry or drop. A dropped event goes to the dead-letter topic if there is one.
_Avoid_: Ack, result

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
A registration at the **Sidecar** for changes of configuration keys. It lives until it is unsubscribed or the sidecar
restarts, and only its ID can end it.
_Avoid_: Watch, stream

**Workflow**:
A function whose progress the **Sidecar** records, so that it goes on after a crash. It decides what happens next and leaves
all side effects to **Activities**.
_Avoid_: Orchestrator, orchestration

**Activity**:
One step of a **Workflow** that does actual work. It may run more than once.
_Avoid_: Task (that is a **Task**), job, step

**Workflow worker**:
The long-running process that takes **Work items** from the **Sidecar**. It executes them itself or passes them on to the
**App**'s web server.
_Avoid_: Task hub, runtime, host

**Work item**:
What the **Sidecar** hands to a **Workflow worker**: one turn of a **Workflow**, or one **Activity**.
_Avoid_: Job, message

**Workflow instance**:
One run of a **Workflow**. The **Client** starts, inspects and steers it, a **Workflow worker** carries it forward.
_Avoid_: Run, execution, job

## State

**State store**:
The **Component** that holds an app's keys and values.
_Avoid_: Database, cache

**State item**:
One key with its value and, when it was read, its **ETag**.
_Avoid_: Record, entry, row

**ETag**:
The store's version mark of a stored value. A write that carries one succeeds only if the value has not changed since.
_Avoid_: Version, revision

**Spent ETag**:
An **ETag** that a successful write has already used. The store does not hand back a new one, so the object must be
loaded again before the next conditional write.
_Avoid_: Stale ETag (that one lost a race to another writer), although the exception for this case is named
`StaleObjectEtags`

**Consistency level**:
How far a write must have spread before it counts: eventual or strong.
_Avoid_: Consistency for both this and **Write concurrency**, though the `Consistency` enum pairs them

**Write concurrency**:
Who wins when two writers meet: first-write refuses a write whose **ETag** no longer matches, last-write overwrites. A
write with an **ETag** is always first-write.
_Avoid_: Locking, plain "concurrency"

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

**Actor runtime**:
The part of the SDK that keeps **Activations** and runs **Turns** on them.
_Avoid_: Container, plain "runtime"

**Activation**:
The time during which one process holds one instance of an **Actor**. An actor has many activations over its life; a new
one starts from the state the **Sidecar** holds.
_Avoid_: Session, instance (that is the PHP object of the activation)

**Turn**:
One call running on an **Activation**: a method, a **Timer**, a **Reminder** or a deactivation. State changes of a turn
are saved together when it returns and discarded when it throws.
_Avoid_: Request, invocation

**Nested turn**:
A **Turn** that starts on an **Activation** while another turn runs there, through **Reentrancy**. Only the outermost turn
saves; a nested turn that throws discards every change made so far, the outer turns' included.
_Avoid_: Sub-call, child

**Reentrancy**:
Permission for a call chain that already holds an **Actor** to call that actor again. The chain is recognised by its
**Reentrancy token**.
_Avoid_: Recursion

**Reentrancy token**:
The ID the **Sidecar** gives a call chain, passed on with every actor call the chain makes.
_Avoid_: Request ID, lock token

**Busy**:
The state of an **Actor** whose **Activation** is just starting, saving or ending, so that no **Turn** may begin. The
refused call did nothing and may be repeated.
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
A schedule that calls a method of the **Remote interface** and dies with the **Activation**.
_Avoid_: Reminder, job

**Reminder**:
A schedule the **Sidecar** stores for an **Actor**. It survives **Deactivation** and activates the actor when it fires.
_Avoid_: Timer, job

## Running calls at the same time

**Task**:
One closure that runs in a **Group**, on its own fiber.
_Avoid_: Job, thread, coroutine, promise

**Group**:
The **Tasks** started together by one `Concurrent::all()` or `Concurrent::race()`. It ends when every task has ended.
_Avoid_: Batch, pool

**Suspend**:
To pause one **Task** at a call so that its siblings go on.
_Avoid_: Block, yield

**Block**:
To hold up the whole process at a call, every **Task** included.
_Avoid_: Suspend, wait (which leaves open which of the two is meant)

**Polled**:
Said of a **Transport** whose open calls the **Scheduler** can check on. Only its calls **Suspend**; others **Block**.
_Avoid_: Async

**Scheduler**:
The one object per process that checks open calls and resumes the **Tasks** waiting on them.
_Avoid_: Event loop (that is the **Host loop**), reactor

**Host loop**:
An event loop of another library, such as Amp or ReactPHP, that drives the **Scheduler** from its own timer.
_Avoid_: Scheduler

**Cancellation**:
Ending the other **Tasks** of a **Group** because one failed or won. A cancelled task still runs its cleanup.
_Avoid_: Abort, kill, timeout
