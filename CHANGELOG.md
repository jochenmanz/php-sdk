# Changelog

All notable changes to this project are documented here. The project follows [Semantic Versioning](https://semver.org/).

## 2.0.0 (unreleased)

First release as `jochenmanz/dapr-php-sdk`, continuing `dapr/php-sdk` 1.2. Upgrading from 1.x requires code changes; see
[UPGRADE-2.0.md](UPGRADE-2.0.md).

### Added

- **Client & transport**
  - `DaprClient::create()` builds a complete client without a container, with a 60 s default timeout, 5 s connect
    timeout, opt-in retries of idempotent calls (never service invocation, actor calls, output bindings, or
    configuration register/unsubscribe), debug call logging, and a replaceable `SidecarTransport` (`GuzzleTransport` by
    default) for easy test fakes.
  - `SidecarConfig` reads `DAPR_HTTP_ENDPOINT`, `DAPR_HTTP_PORT`, `DAPR_GRPC_ENDPOINT`, `DAPR_GRPC_PORT` and
    `DAPR_API_TOKEN` for both HTTP and gRPC clients.
  - Typed promises: every private request builder declares `@return PromiseInterface<T>`.
  - Fiber concurrency: `Concurrent::all()` runs closures at the same time and returns their results under the
    arguments' keys; `Concurrent::race()` returns the first success and cancels the losing tasks and their descendants
    with `TaskCancelled` (a failure before any success is rethrown, like an `all()` failure; the `TaskCancelled`
    message now reads "...because another task in its group settled first.", also for `all()`). The first failure of an
    `all()` group cancels the siblings and their descendants with `TaskCancelled`. Blocking client
    methods suspend the calling task instead of blocking. `Concurrent::capture()` and `Context::run()` carry the
    actor reentrancy token into fibers the SDK did not create. `DaprHttpClient` owns and polls its cURL handle
    (`selectTimeout`, 0.02 s). State is converted first, then every other HTTP handler: no `...Async` methods remain. `Concurrent::delay()` pauses a task without
    holding up the others (it refuses a negative, infinite, NaN or unrepresentable duration with
    `InvalidArgumentException`), and `waitForWorkflowStart()`, `waitForWorkflowCompletion()` and `awaitSidecarStarted()` use it.
    `bulk` publishing throws a `DaprException` for a failure without a per-entry report; `unsubscribe()` throws for an
    error status instead of returning false; a workflow state without a timestamp is refused; `isHealthy()` lets a
    cancellation through and the shutdown handler logs instead of throwing. `DaprLockStore` refuses an acquire (with
    `LockAcquiringException`, not `LockConflictedException`) or release of a key whose acquisition is pending, across
    equivalent store instances, and a late release reply no longer removes a lease acquired meanwhile. `jobs->get()` throws a
    `DaprException` for a job that does not exist, which Dapr 1.19 reports as HTTP 500 (`DAPR_SCHEDULER_GET_JOB`); it
    returns null only for a success without a job. Caller-supplied hydration (`$as` classes with `fromArray()` or a
    constructor) runs in the calling task, after the wait, so it sees that task's actor reentrancy token. A PSR-7 body
    of `invoke()` / `invokeMethod()` is sent while the call blocks. `actor->saveActorState()` returns void and throws a `DaprException` when the
    sidecar does not answer `204`; `actor->getActorState()` throws a `DaprException` with the status for an unexpected
    one; `actor->invokeActorMethod()` refuses a parameter for GET and DELETE instead of dropping it. `actor->createActorReminder()`, `deleteActorReminder()`,
    `createActorTimer()` and `deleteActorTimer()`, and the actor's `createReminder()`, `deleteReminder()`, `createTimer()` and
    `deleteTimer()`, return void and throw a `DaprException` unless the sidecar answers `204`, instead of returning a bool.
  - Concurrency hardening: an empty or ID-less bulk failure report is thrown, not read as success; an `ActorState` in
    the middle of a commit refuses writes, rollbacks and saves with `IllegalStateTransition` and keeps its property
    reads blocking; a cancellation during an actor's `onActivation()` reaches the caller as `TaskCancelled` instead of
    `NotFound`; the streamed entry points (`binaryStore->getStream()`, `crypto->encryptStream()`, `decryptStream()`)
    and a stream body of `binaryStore->set()` wait blockingly; `TaskCancelled::$orphanedSubscription` carries a
    configuration subscription that a cancellation caught after its answer and that could not be unsubscribed;
    `SidecarHandler::awaitSidecarStarted()` polls through the protected `probeHealth()` hook.
  - Host loop adapters `Dapr\Bridge\Amp\HostLoop`, `Dapr\Bridge\React\HostLoop` and `Dapr\Bridge\Swoole\HostLoop` suspend a
    top-level `Concurrent::all()` on the host's loop and pump the scheduler from its timer instead of blocking it. The
    host libraries stay optional (`suggest`); `examples/{amp,react,swoole}` use the adapters.
  - Unified error contract: every SDK exception implements `Dapr\Exceptions\DaprThrowable`; `DaprException` carries HTTP
    status and `errorCode`; `SidecarUnavailable` reports unreachable sidecars; `GrpcException` carries gRPC status,
    details and trailers.
  - Optional native gRPC client (`DaprGrpcClient` / `DaprClient::grpc()`) with pinned, reproducible runtime protobuf
    bindings, byte-preserving shortcuts, token authentication, deadlines and `RpcInvoker` test boundary.
- **Building blocks**
  - Jobs (`schedule`, `get`, `delete`, typed `Job` and `JobFailurePolicy`), cryptography (`encrypt`, `decrypt`,
    `encryptStream`, `decryptStream`), conversation (`converse`, `ConversationMessage`, `ConversationResponse`),
    distributed lock (`lock`, `unlock`, `UnlockStatus`), metadata (`get`, `set`), sidecar (`isHealthy`,
    `awaitSidecarStarted`, `shutdown`, `createShutdownHandler`), state queries, `delete` of several keys (with conditional
    `DeleteTransactionRequest`), `getBulk` (`BulkStateItem`), and bulk pub/sub publishing.
  - Service invocation: `$client->invoke->invoke()` returns the decoded body; `invokeMethod()`
    accepts `HttpMethod`, query parameters, content type and stream bodies; `DaprAppBuilder::invocation()` serves
    invoked methods.
  - Pub/sub routing rules (`Subscription::$rules`, `RoutingRule`) and optional gRPC `StreamingSubscription` for workers
    without an HTTP app server.
  - Configuration subscriptions matching Dapr 1.19 over HTTP: `configuration->register()` returning
    `ConfigurationSubscription`, `unsubscribe()`, and `Dapr\AppCallback\ConfigurationReceiver`
    delivering typed `ConfigurationUpdate`s. The SSE `subscribe()` and
    `SubscribeConfigurationStream` are deprecated and throw `ConfigurationStreamUnsupported` on finite registrations
    after unsubscribing.
  - Dapr 1.19 alpha data APIs: `binaryStore`, `search` and `vector` HTTP handlers with streaming, partial-write failure
    reporting and per-query vector batch results.
- **App callbacks & framework bridges**
  - `Dapr\AppCallback\DaprAppHandler` (PSR-15) and `DaprAppBuilder` serving actors, health, pub/sub discovery and
    single/bulk delivery, input bindings, jobs and service invocation without a container, plus `examples/quickstart`.
  - Symfony bundle (`DaprBundle`) with route loader, actor dependency validation, proxy cache warmer, Messenger
    transport (`DaprPubSubTransport`), Lock store (`DaprLockStore` honoring fixed Dapr leases) and PSR-6 cache pool
    (`DaprCachePool`).
  - Laravel service provider (`DaprServiceProvider`) with route registrar, `DaprClient` singleton binding and
    `dapr:proxies` command.
  - Container adapters `Dapr\Bridge\PhpDi\PhpDiObjectFactory` and `Dapr\Bridge\Psr11\Psr11ObjectFactory`.
- **Actors**
  - `ActorProxy::get()` generates an opcache-friendly PHP proxy class file once per interface (no `eval`), defaulting
    the actor type from the interface name (`ICounter` → `Counter`).
- **Workflows**
  - Durable workflow and activity gRPC runtime (`Dapr\Workflow\Runtime\WorkflowRuntime`) with replay mismatch detection,
    `whenAll`/`whenAny`, typed `TaskFailedException`, activity and child-workflow `RetryPolicy` (`NonRetriableException`),
    deterministic `TaskExecutionId`, `WorkflowContext::createTimer()` (seconds, `DateInterval`, or timestamp), replay-
    stable `getRandomId()` (v2 default), and `DAPR_API_TOKEN` authentication (fail-fast on `UNAUTHENTICATED` /
    `PERMISSION_DENIED`).
  - HTTP workflow lifecycle management (`$client->workflow`: `scheduleNewWorkflow`, `waitForWorkflowStart`,
    `waitForWorkflowCompletion`, `getWorkflowState`, `raiseEvent`, `suspendWorkflow`, `resumeWorkflow`,
    `terminateWorkflow`, `purgeWorkflow`) and optional gRPC `WorkflowClient` for `getWorkflowHistory`,
    `listWorkflowInstances` and `rerunWorkflow`.
- **Documentation**
  - Split documentation into focused guides under `docs/` with `readme.md` as the landing page.
  - `docs/concurrency.md` collects Fiber concurrency in one guide: `Concurrent::all()`, `Concurrent::race()` and
    `delay()`, cancellation with `TaskCancelled`, the calls that still block a group, `Concurrent::capture()` /
    `Context::run()`, and driving the scheduler from a host event loop.

### Changed

- Requires PHP 8.5, Guzzle 8 and targets Dapr 1.19. Runtime dependencies are limited to Guzzle and PSR interfaces;
  containers, frameworks and gRPC are optional.
- `DaprClient` groups calls by building block using short method names (`$client->state->save/get/delete/getBulk/transaction/query`,
  `$client->pubsub->publish`, `$client->secret->get/getBulk`, `$client->binding->send`, `$client->lock->lock/unlock`,
  `$client->invoke->invoke`, `$client->configuration->get`, `$client->jobs->schedule/get/delete`,
  `$client->metadata->get/set`, `$client->workflow->scheduleNewWorkflow/suspendWorkflow/raiseEvent`), with camelCase
  methods and named arguments throughout.
- Handlers take a `SidecarTransport` instead of a Guzzle client and a `PromiseHandler`.
- Exceptions moved to `Dapr\Exceptions` (1.x: `Dapr\exceptions`), including workflow exceptions implementing
  `DaprThrowable`.
- Interfaces dropped the `I` prefix (`IActor` → `Actor`, base class `AbstractActor`; `IRequestMiddleware` /
  `IResponseMiddleware` → `RequestMiddleware` / `ResponseMiddleware`; `IActorReference` and `IManageState` removed in
  favor of `ActorReference` and `StateManager`).
- Actor state caches are public under `Dapr\Actors\Cache\` (`CacheInterface`, `FileCache`, `MemoryCache`).
- Hydration parameter renamed to `as` everywhere (replacing `asType`); values are JSON-encoded and hydrated from
  declared types (`JsonSerializable` / `fromArray()`).
- Consistency is now the `Dapr\Consistency\Consistency` enum.
- No client call silently hides failures: a write the sidecar rejects with `409 Conflict` because an ETag no longer matches throws
  `EtagConflict`, any other failure throws `DaprException`; `state->save()` takes `StateItem`s, `state->get()` returns
  one, and `metadata->set()` returns `void` and throws; `metadata->get()` never returns `null`; `invoke->invoke()` decodes JSON responses and throws `JsonException` on
  malformed JSON; unserved 3xx sidecar responses throw `DaprException` (`invokeMethod()` still returns the called app's
  own 3xx).
- State saves and transaction upserts with a non-empty ETag enforce `first-write` concurrency; state, actor state and
  transactional state reject writes that would be lost and throw on failed writes; `configuration->unsubscribe()`
  returns `true` only for a confirmed `{"ok":true}`; actor client calls reject empty, `.` and `..` path segments.
- Actor types are configured on registration and proxy calls instead of `#[DaprType]`; `ActorConfig` rejects numeric or
  list-keyed actor maps; hosted actors only expose methods declared on interfaces marked
  `#[\Dapr\Actors\Attributes\ActorInterface]` (returning `404 ERR_ACTOR_NOT_FOUND` otherwise).
- Symfony and Laravel bridges resolve the sidecar via `SidecarConfig` (`DAPR_HTTP_ENDPOINT`, then `DAPR_HTTP_PORT`,
  then `3500`) with `http_port` defaulting to `null` (Laravel apps with an older published `config/dapr.php` pinning
  `http_port` should remove that line or set it to `null`).

### Removed

- `Dapr\App`, its router, php-di configuration keys and route parameter injection.
- Deprecated 1.x classes: `Dapr\DaprClient`, `Dapr\Client`, `DaprClientBuilder`, `SecretManager`, `PubSub\Publish`,
  `PubSub\Subscriptions`, `StateManagerOld`, `TransactionalStateOld`.
- Legacy actor proxy generators and the `#[DaprType]` attribute.
- The configurable serialization/deserialization framework and `Dapr\Formats`.
