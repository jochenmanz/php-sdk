# Changelog

This file lists what changes for users of the SDK. The project follows [Semantic Versioning](https://semver.org/).

## 2.0.0 (unreleased)

Version 2.0 is a library that works in any PHP application, with a Symfony bundle and a Laravel service provider. It supports the
building blocks of Dapr 1.19, runs workflows written in PHP, and handles several calls to the sidecar at the same time.

Applications need changes to move from 1.x. The [upgrade guide](UPGRADE-2.0.md) describes them step by step.

### Requirements

- PHP 8.5 with `ext-curl`. The SDK is tested with Dapr 1.19.
- The SDK installs only the PSR interfaces and Guzzle's PSR-7 and promise libraries. Guzzle's HTTP
  client, php-di, FastRoute, Monolog and others are no longer required.
- The SDK uses Dapr's HTTP API. It uses gRPC only for what Dapr does not offer over HTTP: workers, and some calls such as
  the list of jobs. This needs neither a PHP extension nor an extra package.

### Client

See [Creating a Dapr client](docs/client.md).

**New**

- `DaprClient::create()` builds a client from the `DAPR_*` environment variables. Timeouts, retries, logging and the address can
  be set.
- A call costs less than half the CPU time that it takes through Guzzle's HTTP client, because the SDK uses cURL directly.
- `Concurrent::all()` and `Concurrent::race()` run several calls at the same time, without promises. They also work in the event loops
  of Amp, ReactPHP and Swoole. See [Concurrency](docs/concurrency.md).
- Exceptions tell failures apart: `SidecarUnavailable` when the sidecar does not answer, `EtagConflict` for an outdated ETag,
  `MalformedResponse` for an unexpected answer. All exceptions of the SDK implement `DaprThrowable`. `DaprException` has the
  HTTP status and Dapr's error code.
- `FakeSidecar` replaces the sidecar in unit tests. It keeps state, also that of actors, and records published events. See
  [Testing](docs/testing.md).

**Changed**

- Calls are grouped by building block: `$client->state->save()` instead of `$client->saveState()`.
- A failed call always throws. No method returns `false` for a failure any more.
- Calls have a time limit of 60 seconds, connection attempts one of 5 seconds.
- The parameter for the result type is called `as` everywhere.

**Removed**

- `DaprClient::clientBuilder()`, all `…Async()` methods, and the old clients `Dapr\DaprClient` and `Dapr\Client\DaprHttpClient`.
- `Dapr\Mocks\TestClient`. Use `FakeSidecar`.

### Serialization

See [Typed values](docs/client.md#typed-values).

**New**

- Values are read into nested classes, enums and dates according to the declared types, also through constructors.
- Editors and static analysis know the type that `as` names: `$client->state->get('store', 'key', as: Order::class)->value` is
  `Order|null`. This applies to every call with `as`, `valueAs()` or `dataAs()`.

**Changed**

- Implement PHP's `JsonSerializable` to control how a class is written, and a static `fromArray()` to control how it is read.
- Dates are written with microseconds.
- A value that does not fit the type in `as` throws an `InvalidArgumentException`. Scalars are converted by PHP's rules, so `"2"` is
  read as the `int` `2`.

**Removed**

- The serializers and deserializers of 1.x, their configuration, `#[ArrayOf]`, `#[AsClass]`, `#[AlwaysObject]` and
  `Dapr\Formats`.

### Hosting

See [Hosting the app callbacks](docs/hosting.md) and [Deployment](docs/deployment.md).

**New**

- `DaprAppBuilder` builds a PSR-15 handler for all calls from the sidecar: actors, events, input bindings, jobs, invoked
  methods and health checks. It works in plain PHP and with every framework that supports PSR-7.
- A Symfony bundle and a Laravel service provider that are configured in one file.
- Both have commands that run the [workers](docs/deployment.md#workers), and end them at a time or memory limit if you set one.
- For Symfony, also a transport for Messenger, a store for Lock and a pool for Cache.
- Adapters for php-di and any PSR-11 container.
- `dataAs()` on events, jobs, bindings and invoked methods reads the payload into your class.
- What an app calls through the client belongs to the trace of the request, event or workflow that started it, or to the active span
  of OpenTelemetry. In an app that has OpenTelemetry switched on, every callback, activity and call also gets a span of its own. See
  [Tracing](docs/hosting.md#tracing).
- Static analysis reports closures and actor classes of the wrong type.

**Changed**

- An unhealthy app answers `503` instead of `500`, and a request with a wrong API token `401` instead of `404`. The health check
  needs no token any more, because Dapr sends none.

**Removed**

- `Dapr\App` with its router, its php-di configuration, `#[FromBody]` and `DaprResponse`. Use the router of your framework or your own.
- `Dapr\Middleware`. Wrap the handler, or use the middleware of your framework.

### State

See [State](docs/building-blocks.md#state).

**New**

- `$client->state->query()` searches stores that support queries.
- `StateTransactionRequest::outboxEvent()` publishes an event together with a transaction, so that neither gets lost.
- `save()` and `delete()` take several items in one call.
- `StateItem::withValue()` replaces the value of a loaded item and keeps its ETag.

**Changed**

- The consistency is an enum, `Consistency`, also in `#[StateStore]`.
- A write with an ETag fails if the stored value has changed, even if last-write was requested.
- `StateManager` only loads and saves objects; use `$client->state` for single keys. It throws when a write fails, and refuses to save
  an object twice with the same ETags.
- `StateManager` can load objects with computed properties, and does not store these.
- `StateItem` is read-only.

**Removed**

- `TransactionalState`, because it lost changes inside arrays and objects without an error. Keep the object under one key, or use
  `$client->state->transaction()` or `StateManager`. The [upgrade guide](UPGRADE-2.0.md#6-state) says when to use which.

### Actors

See [Actors](docs/actors.md).

**New**

- Actors can read their timers and reminders with `getTimer()`, `listTimers()` and `listReminders()`.
- `$client->actor->deleteReminders()` deletes the reminders of an actor or of a whole type.
- A reminder can say what Dapr does when it fails, with `failurePolicy`.
- `ActorWorker` hosts actors in a process without a web server.
- `ActorConfig(keepActive: true)` keeps actors in memory if one long-running process serves the app.
- A busy actor answers `503` to a call that does not belong to the running one, so two calls cannot mix, whichever PHP process
  they reach. This needs a [writable folder for temporary files](docs/actors.md#busy-actors).
- If a nested call of an actor fails and undoes the changes of the outer one, the outer call reports an error unless it learned of
  the failure. See [An actor that calls itself through others](docs/actors.md#an-actor-that-calls-itself-through-others).

**Changed**

- An actor is registered with its type, which replaces `#[DaprType]`.
- Callers reach only the methods of interfaces marked with `#[ActorInterface]`.
- An actor lives for one call by default, so several PHP processes can serve it. `onActivation()` runs before each call.
- Actor classes that Dapr could not call are rejected when they are registered.
- The state of an actor is an object of an ordinary class: `$this->state(CartState::class)`. Changes inside arrays and objects are
  saved too. All properties of a class are loaded at once, and only what has changed is written. The stored data stays the same.
- Every actor extends the class `Actor`. The interface `IActor` and `ActorTrait` are gone.
- Actor calls have no HTTP method any more, because Dapr does not pass it on.
- Proxy classes are written to files that opcache can keep. There are no proxy modes to choose from.

**Removed**

- `#[DaprType]`, `#[Get]`, `#[Post]`, `#[Put]` and `#[Delete]`, the classes in `Dapr\Actors\Generators` and `ActorRuntime`.
- `ActorState`. See [the upgrade guide](UPGRADE-2.0.md#state-of-actors).
- The caches of actor state and their setting. State is always read from Dapr.

### Pub/sub

See [Pub/sub](docs/pubsub.md).

**New**

- `publishBulk()` sends several events in one call and reports which of them failed.
- A `CloudEvent` can have attributes of your own, `extensions`, and a `dataSchema`.
- Subscriptions support routing rules, dead-letter topics, bulk delivery and metadata.
- `#[Subscription]` on a handler class declares its topics.
- `TopicWorker` receives events in a process without a web server.

**Changed**

- A `CloudEvent` is complete when it is created, and read-only.
- `publish()` sends a `CloudEvent` as it is. 1.x wrapped it into a second event.
- Text and binary data with a content type other than JSON is sent unchanged.
- A handler answers with a `DeliveryStatus`: `Success`, `Retry` or `Drop`.

**Removed**

- `Dapr\PubSub\Publish`, `Dapr\PubSub\Topic` and `Dapr\PubSub\Subscriptions`. Publish with `$client->pubsub->publish()`.

### Service invocation, bindings and secrets

See [Building blocks](docs/building-blocks.md).

**New**

- `$client->invoke->invoke()` returns the decoded body of the answer. `invokeMethod()` still returns the response, and also takes query
  parameters, a content type and a stream as the body.
- `DaprAppBuilder::invocation()` serves the methods that other apps call.
- `DaprAppBuilder::binding()` receives the events of input bindings.

**Changed**

- `invokeMethod()` calls its HTTP headers `headers` instead of `metadata`.
- A secret is an array of strings by name. An answer with other values throws a `MalformedResponse`.

### Workflows (new)

See [Workflows](docs/workflows.md).

- Write workflows and activities in PHP, with retries, timers, child workflows, external events and parallel activities.
  `WorkflowWorker` runs them in its own process or in your web server.
- Wait for a step with `$ctx->callActivity('Charge')->await()`, also in the functions that a workflow calls. A workflow
  that uses `yield` is refused.
- In its own process, the worker remembers the history of an instance, so that long workflows stay fast.
- Change a workflow while instances are running, with `isPatched()` or several registered versions.
- Call activities and child workflows of other apps, and start independent workflows. Share the history of a workflow with what it
  calls.
- Name the type of a result with `as`: `$ctx->callActivity('Load', as: Order::class)->await()` returns an `Order`, which editors and
  static analysis understand.
- Start, pause, resume, stop, repeat and delete workflows with `$client->workflow`, and read their state and history. `forApp()` does
  this for another app, and `startAt` starts a workflow later.
- Test workflows without Dapr with `WorkflowTester`, including time and events.

### More building blocks (new)

See [Building blocks](docs/building-blocks.md).

- **Jobs:** schedule, read, list and delete jobs, and handle them with `DaprAppBuilder::job()`.
- **Configuration:** read values and subscribe to changes. `ConfigurationWorker` follows a store in a long-running process.
- **Locks:** `$client->lock`.
- **Cryptography:** encrypt and decrypt data and streams.
- **Conversation:** talk to language models, let them call your functions, and limit or shape their answers.
- **Binary store, search and vector stores:** alpha features of Dapr 1.19.
- **Sidecar and metadata:** wait until the sidecar is ready, stop it, and read or extend its metadata.

### Security

- API tokens and secret keys do not appear when an object of the SDK or a `DaprException` is dumped.
- [SECURITY.md](https://github.com/jochenmanz/php-sdk/blob/main/SECURITY.md) says how to report a problem.

### Agents and documentation

- The guides in [docs](docs) cover every building block. The package contains a skill that teaches AI coding agents to use the SDK.
