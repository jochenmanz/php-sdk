# Dapr PHP SDK - Agent Guide

## Project Overview

This is the official PHP SDK for [Dapr](https://dapr.io/), a portable, event-driven, microservices runtime. The SDK provides PHP developers with tools to interact with Dapr building blocks.

## Architecture

### Core Components

- **`DaprAppHandler`** (`src/AppCallback/DaprAppHandler.php`): PSR-15 `RequestHandlerInterface` that serves every sidecar-to-app call: actor config/methods/timers/reminders/deactivate, health, pub/sub discovery and single/bulk delivery (including routing-rule paths), input bindings, jobs and invoked methods. The topic, binding and invocation callbacks (`TopicCallbacks`, `BindingCallbacks`, `InvocationCallbacks`) register their own routes. Its constructor is internal: applications use the builder, the bridges wire it as a service. It has its own route table (`routes()`), no router or container dependency, and passes unmatched requests to an optional fallback handler.
- **`DaprAppBuilder`** (`src/AppCallback/DaprAppBuilder.php`): Builds a working `DaprAppHandler` with defaults for every collaborator and registers actors, topics, bindings and jobs. It offers its `DaprClient` and logger to handler and actor classes; the default logger is `Helpers\Internal\ErrorLogger`. `examples/frameworkless/index.php` is the plain-PHP host; `SapiEmitter` writes the response.
- **`DaprClient`** (`src/Client/DaprClient.php`): Facade that holds one handler per building block (`state`, `actor`, `pubsub`, ...),
  created on first use. Applications call `create()`; inside the SDK and in tests, `DaprClient::over($transport)` takes any transport.
- **`CurlTransport`** (`src/Client/Internal/Transport/CurlTransport.php`): Sends the requests with `ext-curl`, with a default 60 s
  timeout, 5 s connect timeout, opt-in retries of idempotent calls and request logging. It takes the endpoint and the API
  token from a `SidecarConfig`. `CurlCalls` keeps the calls in flight, `CurlAttempt` is one request with its answer,
  `CallPolicy` decides on retries, the log and the outcome, and `StreamedCall` serves answers that the caller reads itself.

### Contracts every handler follows

- **Errors.** Every SDK exception implements `Dapr\Exceptions\DaprThrowable`. A `SidecarTransport` turns an error
  response into `DaprException::fromResponse()` (HTTP status plus the sidecar's `errorCode`) and a request without a response
  into `SidecarUnavailable`, or `ConnectionFailed` when nothing was sent.
- **Transport.** Handlers depend only on `Client\Internal\Transport\SidecarTransport::request($method, $path, $options)` with
  the SDK's own options (`body`, `query`, `headers`, `stream`); `CurlTransport` is the default.
  Guzzle's HTTP client is no dependency (only the tests use it), but its promises (`GuzzleHttp\Promise`) and PSR-7 classes
  (`GuzzleHttp\Psr7`) are. An operation without an HTTP API
  goes through `Client\Internal\Transport\RpcTransport::call($method, $request)`, which the handler takes as an optional last
  argument; `GrpcTransport` is the default and opens a connection per call.
- **Configuration.** `Client\SidecarConfig::fromEnvironment()` is the only reader of `DAPR_*` variables, for HTTP
  (`CurlTransport`) and for gRPC (`GrpcTransport`, `Grpc\Internal\Channel`).
- **Requests.** An operation is one public method that reads top to bottom: it builds the request, gets the response from
  `Await::response($this->transport, $method, $path, $options)`, and then reads that response as ordinary code in the
  calling task. Do not process responses in promise callbacks or split the request into a private twin; add a private
  method only for what several operations share. Use `Await::on($promise, $this->transport)` where the promise itself is
  needed: several requests at once (`StateHandler::delete()`), or one that is inspected after a cancellation
  (`ConfigurationHandler::subscribe()`). Both are generic, so results need no `@var` cast or `@mago-expect`.
- **Concurrency.** `Await` suspends the calling task inside `Concurrent::all()` when the transport is a
  `PollableTransport` that reports `isPolled()`, and waits (blocks) otherwise. `Concurrency\Internal\Scheduler` (one per
  process) polls every `Ticker` without waiting. When no task can go on, `IdleWait` sleeps in the one `NetworkTicker` that has
  something in flight (the cURL calls of a client, or a gRPC connection) until its network is ready; with several, it looks at
  each in short turns. `Bridge\{Amp,React,Swoole}\HostLoop` drives it from the host's own timer and
  fiber through `Concurrency\HostDriver`, the public part of the scheduler (the host library remains optional). `Task`
  and `Group` guard their own lifecycle
  (`TaskPhase`, `Cancellation`, `GroupPhase`); `TaskRunner` owns the fibers. Per-fiber state that tasks must inherit
  is kept in a `FiberLocal` (as in `ReentrancyTokenContext`). Wait inside a
  handler with `Concurrent::delay()`, never `usleep()`; a `catch` around a suspending call should name `DaprException`,
  never `\Throwable` or `DaprThrowable`, so `TaskCancelled` propagates. A class that checks state, suspends on a call,
  and then acts (the lock store, `ActorStates`) must treat the suspension as an
  interleaving point. Caller code (hydration into `$as`, callbacks) runs in the calling task, never inside a promise
  callback. Entry points that pass a stream to or from the caller (`getStream()`, `encryptStream()`,
  PSR-7 bodies) wait synchronously instead. A PHP property hook must not wait: PHP holds its recursion guard while the
  fiber is suspended.
- **Public API.** `CONTRIBUTING.md` says what it is, and 2.x may add to it but not remove or change it.
  Classes in an `Internal` namespace may change, and so may members marked `@internal`; nothing public
  may take or return them. `@experimental` marks what depends on an alpha API of Dapr or on the scheduler; it may change too. Everything else is public API: put a new class into `Internal` unless applications need
  it. When other parts of the SDK need more of a public class than applications do, move that into an internal class and hand
  it out through one `@internal` method (`Registry::handlers()`). Value
  objects are `final`, and `readonly` unless callers change them after construction. A class stays open only as an extension
  point; tests use `FakeSidecar` instead of mocks.
- **Actor proxies.** `ActorProxy::get()` returns an instance of a class that `Actors\Internal\ProxyClass` generates
  once per interface (methods by `ProxyMethod`) and `ProxyCache` writes to a PHP file and `require`s, so opcache keeps
  it; never `eval()`. The file name carries a version of the interface files and `GENERATOR_VERSION` (bump it when the
  generated source changes). Symfony warms the files in `ActorProxyCacheWarmer`, Laravel in `dapr:proxies`.

### Building Blocks

1. **State Management** (`src/State/`): StateItem, and StateManager, which loads and saves objects and
   remembers their ETags
2. **Actors** (`src/Actors/`): the base class `Actor`, ActorProxy, ActorConfig.
   Behind `Internal\ActorRuntime`, `Internal\KeyLedger` decides who may use an actor and hands out a ticket for each phase; it
   does no I/O. `Internal\Activation` creates actors, `Internal\Settlement` commits and rolls back.
   `Actor::state()` hands out plain objects. `Internal\ActorStates` loads and saves those of one activation, and finds changes by
   comparing the JSON of each property (`Internal\TrackedProperty`) with what was saved last.
   Whoever holds a ticket finishes it, and unwinds it in a `finally` block.
   `ActorWorker` hosts actors over a gRPC stream: `Internal\ActorStream` turns each call into the HTTP callback
   (`Internal\StreamedCall`) that `DaprAppHandler` or the app's web server serves.
3. **Pub/Sub** (`src/PubSub/`): Subscription, CloudEvent. `TopicWorker` receives events over gRPC streams:
   `Internal\TopicStreams` turns each one into the HTTP delivery that `DaprAppHandler` (or the app's web server) serves,
   so there is one implementation of topic handling.
4. **Bindings** (`src/Client/Handlers/BindingHandler.php`): Input/Output bindings
5. **Secrets** (`src/Client/Handlers/SecretsHandler.php`): Secret store access
6. **Configuration**: `ConfigurationHandler` over HTTP; `src/Configuration/ConfigurationWorker` learns over a gRPC stream
   which keys have changed, and reads their values from the store
7. **Workflows**: `WorkflowHandler` manages instances over HTTP. `src/Workflow/` runs them: `WorkflowWorker` is the
   public entry, `WorkItemLoop` is its gRPC session, a `WorkItemExecutor` does the
   work (`LocalExecutor` here, `HttpExecutor` in the app through `WorkflowCallbacks`), and `OrchestrationExecutor` runs the
   workflow function against a history, on a `WorkflowFiber` that `Task::await()` suspends. One run is a `Replay`, whose parts are in `Workflow/Internal/Replay/`:
   `RecordedHistory` folds the events and is only read afterwards, `TaskSchedule` numbers the tasks, `TaskIds` derives
   their IDs, `TaskResolver` finds their outcomes, `RetryChains` and `EventWaits` advance retries and event waits, and
   `ReplayClock` holds the time that the workflow sees. Sequence IDs must be
   allocated in the same order on every replay. Every answer for a workflow turn, failures included, must repeat the
   recorded patches (`WorkflowVersion`), or Dapr stalls the instance.

### gRPC

`src/Worker/Internal/StreamWorker` runs every worker: it alone reconnects, backs off and handles stop signals, and calls a
`StreamSession` (`WorkItemLoop`, `TopicStreams`, `ConfigurationStream`, `ActorStream`) for each connection. All but the
configuration stream run their work in a `WorkScope`, which resets the services of the framework (`FreshServices` of each bridge) once nothing runs.

`src/Grpc/` serves only features that have no HTTP API (`docs/adr/0002-grpc-where-http-has-no-api.md`): never add a
gRPC twin of an HTTP call. `Http2\Connection` is a custom client over a stream socket, polled by the scheduler as a
`Ticker`. It dispatches the frames of a `FrameSocket`: `ResponseReader` handles those of a response, `PeerSettings` holds
what the server permits, and `Multiplexer` opens, sends and ends the streams within these limits. `Codec` encodes and
decodes messages as arrays (`Protobuf\Encoder`, `Protobuf\Decoder`) using `Schema`, generated by
`scripts/generate-grpc-schema.php`; to use another call, add it to the list in that script. Await gRPC messages with `Await::polled()`. A signal handler may
only set a flag, because interrupting a socket write could corrupt the stream. Workers that run code of the app open their connection with
`Channel::openForBlockingWork()`: `Http2\RelayProcess` holds it in a second PHP process (`relay-to-sidecar.php`, `Http2\Relay`), which
answers the pings of the sidecar while that code blocks.

### Explicit lifecycles

State that changes over an object's life is an enum or a small set of readonly variants, not a bool or a nullable field.
The object that holds the state guards its transitions and throws `Dapr\Exceptions\IllegalStateTransition` for misuse by
the caller; input from the sidecar (callbacks) is tolerated, never rejected. An outcome that is not known is a state of
its own. `docs/state-machines.md` documents every machine with its states, invariants, transitions and what can happen in
between, and lists known deviations: read it before you change one, and update it with the code.

### Dependency Injection

`Dapr\Bridge\Internal` holds the rules that the Symfony bundle and the Laravel provider share: `CallbackSettings` registers the configured callbacks in `AppCallbacks`, `ActorSettings` reads durations and default actor types, and `ClientHandlers` finds the handlers of the client, so a new property of `DaprClient` is a service in both. Change a rule there, not in one bridge.

The core needs no container. `DaprAppBuilder` wires the handler directly, and handlers, workflows and actors are built through `Dapr\Actors\ObjectFactory` (default `Internal\ConstructorObjectFactory`). The bridges register handlers by service ID instead, through the internal `HandlerResolver`. Containers plug in through adapters: `Dapr\Bridge\PhpDi\PhpDiObjectFactory`, `Dapr\Bridge\Psr11\Psr11ObjectFactory` (Symfony) and `Dapr\Bridge\Laravel\Internal\LaravelObjectFactory`.

`php-di/php-di` is used only by `Dapr\Bridge\PhpDi`.

### Client Handlers

`DaprClient` composes one handler per building block in `src/Client/Handlers/`, each constructed with the shared
`SidecarTransport`: `StateHandler`, `ActorHandler`, `PubSubHandler`, `BindingHandler`, `SecretsHandler`, `InvokeHandler`,
`WorkflowHandler`, `ConfigurationHandler`, `LockHandler`, `MetadataHandler`, `SidecarHandler`, `JobsHandler`,
`CryptoHandler`, `ConversationHandler`, `BinaryStoreHandler`, `SearchHandler` and `VectorHandler`. Each operation is one
blocking-looking method (see Concurrency above); there are no `...Async` methods on the HTTP handlers. Request metadata becomes `metadata.<name>` query
parameters through `Helpers\Internal\MetadataQuery::from()`.

## Documentation

`GLOSSARY.md` defines the project's words; use its terms in code, tests and docs, and update it when a term is added or
changes meaning. `docs/adr/` records decisions that are hard to reverse.

`readme.md` is the landing page. The guides are in `docs/`: `getting-started.md` (a first app, for readers who do not know
Dapr), `client.md` (what all client calls share), `building-blocks.md`, `pubsub.md`, `hosting.md` (including Symfony and Laravel),
`actors.md`, `workflows.md`, `concurrency.md`, `testing.md`,
`deployment.md` (including all workers) and `features.md` (everything that is supported, and what is not). Update the guide when a
public method changes. A guide starts with what the reader can do, then shows the simplest example, then the details. Say each
thing once and link to it, explain a term before you use it, and leave out internals and history.

`resources/boost/skills/dapr-php-sdk/SKILL.md` teaches coding agents to build apps with the SDK. It ships in the package;
the path is the one Laravel Boost reads. Update it when an API it shows changes. `DocumentationTest` checks the PHP
snippets and links of the skill, the readme, the guides and `UPGRADE-2.0.md`, and builds and tests the app of
`getting-started.md` from its text. It skips snippets that start with `// 1.x`.

`examples/` holds small apps that each show one thing and start with `dapr run`. `examples/run.sh` runs them all; CI does too.
`tests/HostLoops/` checks the concurrency scheduler in Amp, ReactPHP and Swoole.

## Code Style

- **Namespace**: `Dapr\` maps to `src/`
- **PSR-4 Autoloading**: Standard PHP autoloading
- **PHP 8.5+**: Uses attributes (#[\Override]), named arguments, union types
- **Visibility**: Constructor promotion; `private` unless a subclass or a public contract needs more
- **Return Types**: Explicit return types on all methods
- **Immutability**: Preference for immutable state where possible

## Testing

### Unit Tests

Location: `tests/`

Run unit tests:
```bash
composer test
composer test:parallel                  # in two processes; "-- -j4 tests/State" for four, and for a part
# or directly:
./vendor/bin/phpunit -c phpunit.xml --testdox
```

Coverage needs Xdebug or PCOV (neither is a Composer requirement):
```bash
composer test:coverage
```

`composer mutation:changed` shows which changes to your lines no test would notice; "Mutation testing" in `CONTRIBUTING.md`
explains the result and the baseline per area.
A test that fails under Infection for another reason than the mutant raises the score falsely. Therefore start processes with
`['null']` descriptors, not `['file', '/dev/null', 'w']`: Infection replaces PHP's file streams.

### Test Structure

- `tests/` mirrors the folders of `src/`: the tests of `Dapr\Actors` are in `tests/Actors/`, in the namespace
  `Dapr\Tests\Actors`. Tests of the client handlers are in `tests/Client/Handlers/`. A class does not need a test file of its
  own: classes behind a seam are tested through it, as `KeyLedger` through actor callbacks in `TurnScheduleTest`.
- `DaprTests.php`: Base test class that offers HTTP mocking helpers. Pure unit tests may extend `PHPUnit\Framework\TestCase` instead.
- Tests queue HTTP answers in a `Mocks\MockTransport`, which also keeps the requests
- A long test class is split by topic (`RetryTest`, `ExternalEventTest`, ...); what several of them need is in an abstract
  `...TestCase` next to them. Classes that only one test file uses may stay in that file, above the test class.
- Shared fixtures are in `tests/Fixtures/`, stand-ins and harnesses in `tests/Mocks/`, one class per file (PSR-4).
- The group `swoole` needs the Swoole extension and runs in its own workflow; `phpunit.xml` leaves it out.

### Writing Tests

Users of the SDK test with `Dapr\Testing\FakeSidecar` (`src/Testing/`). Its state responses match Dapr 1.19's
`state.in-memory`. `WorkflowTester` plays the sidecar for the real workflow engine; a new kind of action has to be added to
its `Internal\WorkflowActions` too.

Test what an application or the sidecar can observe, in the words of `GLOSSARY.md`. Do not test language features or the
shape of the code: final or readonly classes, constructor properties, enum values, lists of methods. Do not repeat a rule on
a second level unless it can fail there on its own.

1. Extend `DaprTests` base class
2. Use `getHttpClientStack([...responses])` to create a transport with mock responses and a request history
3. Use `getNewStateHandler($stack->client)` and its siblings (`getNewActorHandler()`, `getNewPubSubHandler()`, ...)
   to build a handler on that client
4. Test assertions: `assertRequestMethod()`, `assertRequestUri()`, `assertRequestQueryString()`, `assertRequestBody()`

### Integration Tests

Requires Docker and PHP 8.5. Run with:
```bash
composer integration-tests
```

This starts Dapr, Redis and the test app, runs `tests/integration`, and cleans up.

## Linting & Formatting

Static analysis and formatting with Mago:
```bash
composer lint      # Run linter
composer format    # Run formatter
composer analyze   # Run static analysis
# or directly:
mago lint
mago fmt
mago analyze
```

Configuration: `mago.toml`

`composer types` checks the types that applications see: PHPStan analyzes `tests/Types/`, which states the expected type of each
call. Every parameter `$as` has the same conditional return type, and `Hydrator::hydrate()` guarantees it. PHP cannot express it,
so copy it as it is.

### Maintainability

`bca check` ([big-code-analysis](https://github.com/dekobon/big-code-analysis)) runs in CI with the limits in `bca.toml`.
`.bca-baseline.toml` lists the code that was above a limit already; it may only improve. Split code that exceeds a limit
instead of adding it to the baseline.

## Key Dependencies

Runtime (`require`): `guzzlehttp/psr7`, `guzzlehttp/promises`, `psr/http-factory`,
`psr/http-message`, `psr/http-server-handler`, `psr/log`, and the extensions `ctype`, `curl`, `filter`, `json` and
`mbstring`.

Optional, listed under `suggest` and installed through `require-dev` for tests:
- `php-di/php-di`, `psr/container`: `src/Bridge/PhpDi`, `src/Bridge/Psr11`
- `symfony/*`, `illuminate/*`: `src/Bridge/Symfony`, `src/Bridge/Laravel`

A new optional package also needs an entry in `scripts/check-package.php`, which installs the released archive with only
the packages of each bridge (see CONTRIBUTING.md).

Test and example only (`require-dev`): `php-di/php-di`, `monolog/monolog`, `phpunit/phpunit`.

## Development Workflow

1. Create feature branch from `main`
2. Write tests first (TDD recommended)
3. Implement changes in `src/`
4. Run `composer test` to verify unit tests pass
5. Run `composer lint` to verify static analysis passes
6. Run `composer integration-tests` for integration tests (requires Docker)
7. Submit PR with clear description

## Common Patterns

### Handler Registration
```php
$handler = (new \Dapr\AppCallback\DaprAppBuilder())
    ->actors(['MyActor' => MyActor::class])
    ->topic(new Subscription('pubsub', 'orders'), $onOrder)
    ->fallback($myRoutes)
    ->build();
(new \Dapr\AppCallback\SapiEmitter())->emit($handler->handle(ServerRequest::fromGlobals()));
```

### Actor Definition
1. Define an interface for callers
2. Extend the base class `Actor` and implement the interface
3. Register the type with `DaprAppBuilder::actors(['Type' => MyActor::class])` (or the bridge's `actors` config)
4. Call it with `new ActorProxy($client->actor)->get(IMyActor::class, $id, 'Type')`

### State Management
```php
$client->state->save('store', new StateItem('key', $value));
$item = $client->state->get('store', 'key');
$client->state->save('store', $item->withValue($newValue)); // sends the ETag
```

## Version Requirements

- PHP: ^8.5 (CI tests 8.5 and 8.6)
- Dapr Runtime: 1.19.0+ (for integration tests)
