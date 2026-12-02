# Changelog

All notable changes to this project are documented here. The project follows [Semantic Versioning](https://semver.org/).

## 2.0.0 (unreleased)

First release as `jochenmanz/dapr-php-sdk`, continuing `dapr/php-sdk` 1.2. Upgrading from 1.x needs code changes; see
[UPGRADE-2.0.md](UPGRADE-2.0.md).

### Added

- Optional native gRPC client (`DaprGrpcClient`) with typed runtime RPC requests/results, byte-preserving shortcuts,
  token authentication, deadlines and SDK status exceptions. Runtime protobuf generation is pinned and reproducible.
- Workflow history, paginated instance-ID listing and rerun through the optional gRPC `WorkflowClient`.
- The workflow worker sends `DAPR_API_TOKEN` on every sidecar call (`TaskHubGrpcWorker` takes it as `apiToken`). Its
  call failures are `GrpcException`s with the sidecar's status and trailers, and a rejected token (UNAUTHENTICATED
  or PERMISSION_DENIED) ends `WorkflowRuntime::start()` at once instead of reconnecting.
- Streaming pub/sub subscriptions without an HTTP app server, with explicit success/retry/drop acknowledgements
  and cancellation. The Dapr 1.19 alpha stream supports individual events; callback subscriptions retain bulk/routing.
- Configuration subscriptions that match Dapr 1.19 over HTTP: `configuration->register()` and `registerAsync()` return
  a `ConfigurationSubscription` with the sidecar's ID, and `Dapr\AppCallback\ConfigurationReceiver`, a PSR-15 handler
  for one store that you mount, passes each change as a typed `ConfigurationUpdate` (current items and deleted keys,
  keys read from the payload). Registration and unsubscribe are never retried automatically. The SSE
  `configuration->subscribe()`, `subscribeAsync()` and `SubscribeConfigurationStream` are deprecated; given Dapr's
  finite registration, they unsubscribe it and throw `ConfigurationStreamUnsupported` instead of leaking it.
- Binary store, search and vector HTTP handlers with typed results, stream/binary support, partial-write failures
  and independent vector batch-query errors. These operations use the Dapr 1.19 alpha APIs.
- **Workflows.** An orchestration and activity runtime over gRPC (`Dapr\Workflow\Runtime\WorkflowRuntime`) with replay
  mismatch detection, fan-out and fan-in, typed task failures, activity and child-workflow retry policies, and task
  execution IDs. Workflow management over HTTP through `$client->workflow`.
- **App callback handler.** `Dapr\AppCallback\DaprAppHandler`, a PSR-15 handler for every sidecar-to-app call:
  actors, health, pub/sub discovery and single and bulk delivery, input bindings and jobs. `DaprAppBuilder` builds it
  without a container.
- **Framework bridges.** A Symfony bundle with a Messenger transport over pub/sub, a Lock store, and a PSR-6 cache
  pool over a state store. A Laravel service provider and facade. Object factories for php-di and any PSR-11
  container.
- **Building blocks.** Jobs, cryptography, conversation, configuration (get and subscribe), distributed lock,
  metadata, state queries and bulk publish.
- `DaprClient::create()` builds a complete client without a container.
- Typed promises: every `...Async` method declares what it resolves to (`PromiseInterface<T>`).
- `ActorProxy::get()` returns an object that implements the actor interface. Its class is generated once into a PHP
  file (opcache-friendly, no `eval`); the Symfony cache warmer and `php artisan dapr:proxies` generate them ahead of
  time.
- Service invocation: `$client->invoke->call()` returns the decoded body; `invokeMethod()` takes query parameters, a
  content type and raw or stream bodies; `DaprAppBuilder::invocation()` serves methods that other apps invoke.
- Workflow management: `waitForWorkflowStart()`, `waitForWorkflowCompletion()` and `WorkflowState::getOutput()`,
  `getInput()`, `getCustomStatus()` and `getFailureMessage()`.
- Pub/sub routing rules (`Subscription::$rules`, `RoutingRule`).
- Typed results: `getBulk()` returns `BulkStateItem`s that keep per-key errors, `unlock()` returns `UnlockStatus`,
  and `converse()` takes `ConversationMessage`s and returns a `ConversationResponse`. The new `deleteBulk()`
  accepts a list of keys and explicit `DeleteTransactionRequest` objects for conditional deletes.
- `$client->sidecar->shutdown()`; `examples/quickstart` is a complete app in one file.
- The documentation is split into `docs/` guides; `readme.md` is the landing page.
- A transport boundary: handlers send through `SidecarTransport` (`GuzzleTransport` by default), and
  `DaprClient::create(transport: ...)` replaces it, for example with a fake sidecar in tests.
- `SidecarConfig` reads `DAPR_HTTP_ENDPOINT`, `DAPR_HTTP_PORT`, `DAPR_GRPC_ENDPOINT`, `DAPR_GRPC_PORT` and
  `DAPR_API_TOKEN` for both the HTTP client and the workflow runtime.
- `DaprClient::create()` has a 60 s default timeout (subscriptions exempt) and opt-in `retries` of idempotent calls,
  never of service invocations. The Symfony and Laravel configuration take the same settings under `client`.
- `invoke->invokeAsync()`.
- `crypto->encryptStream()` / `decryptStream()`, `configuration->unsubscribeAsync()`, and the `HttpMethod` enum for
  service invocation.
- `ActorProxy::get()` defaults the actor type to the interface name (`ICounter` calls `Counter`).
- `WorkflowContext::createTimer()` takes seconds (with fractions), a `DateInterval` or a time to fire at.
- The Symfony bundle validates actor dependencies when the container is built, and its Lock store honours Dapr's fixed
  lock lease and reports an uncertain release.
- Typed jobs (`Job`, `JobFailurePolicy`) and configuration items; stopping a configuration subscription unsubscribes on
  the sidecar.
- `DaprClient::create()` takes a `timeout`, and its logger records every sidecar call at debug level.
- One error contract: every SDK exception implements `DaprThrowable`; `DaprException` carries the sidecar's HTTP
  status and `errorCode`; `SidecarUnavailable` reports a sidecar that could not be reached.
- `WorkflowContext::getRandomId()` returns a distinct replay-stable ID on every call (version 2 by default).

### Changed

- The workflow exceptions (`TaskFailedException`, `ExternalEventTimeoutException`, `NonDeterministicWorkflowException`,
  `NonRetriableException`, `ContinueAsNewException`) implement `DaprThrowable`. `ActorConfig` rejects a list of classes
  without actor types instead of registering the type `0`; a purely numeric type such as `'42'` is refused for the same
  reason (PHP turns that key into an integer).
- A 3xx answer from the sidecar is a `DaprException` instead of a success, so a redirected publish or write no longer
  reads as confirmed. `invokeMethod()` still returns the called app's own 3xx.
- The Symfony and Laravel bridges find the sidecar like `DaprClient::create()`: `DAPR_HTTP_ENDPOINT`, then
  `DAPR_HTTP_PORT`, then 3500. `http_port` defaults to `null`; set it to pin a sidecar on localhost. A Laravel app
  that published `config/dapr.php` keeps `'http_port' => env('DAPR_HTTP_PORT', '3500')` and so keeps pinning
  localhost: remove that line or set it to `null`.
- Requires PHP 8.5 and targets Dapr 1.19. Guzzle 8.
- The client groups its calls by building block (`$client->state`, `$client->pubsub`, …).
- SDK methods and named arguments use camelCase.
- Exceptions live in `Dapr\Exceptions` (1.x: `Dapr\exceptions`).
- Interfaces drop the `I` prefix: `IActor` is `Actor` (the base class is now `AbstractActor`), `IRequestMiddleware`
  and `IResponseMiddleware` are `RequestMiddleware` and `ResponseMiddleware`. `IActorReference` and `IManageState` are
  removed in favour of `ActorReference` and `StateManager`.
- The actor state caches are public: `Dapr\Actors\Cache\CacheInterface`, `FileCache`, `MemoryCache`.
- The hydration target is named `as` everywhere (`StateHandler` used `asType`).
- Client methods use the JS SDK's names: `state->save/get/delete/getBulk/saveBulk/deleteBulk/transaction/query`
  (`trySave`, `tryDelete`, `getWithEtag`, `queryRaw`), `pubsub->publish`, `secret->get/getBulk`, `binding->send`,
  `lock->lock/unlock`, `invoke->invoke`, `configuration->get`, `jobs->schedule/get/delete`, `metadata->get/set`, and
  `workflow->scheduleNewWorkflow/suspendWorkflow/raiseEvent`. `StateManager` has `save` and `get`.
- Handlers take a `SidecarTransport` instead of a Guzzle client and a `PromiseHandler`.
- No client call hides a failure: `trySave()` and `tryDelete()` return `false` only on an ETag mismatch and
  throw otherwise; `saveBulk()` and `set()` return nothing and throw; `get()` never returns null.
  `getWithEtag()` returns a `StateItem`.
- `invoke->call()` decodes JSON responses only and throws `JsonException` on a malformed one.
- Consistency is the `Dapr\Consistency\Consistency` enum.
- Actor types are configured when an actor is registered and called, not with an attribute.
- A hosted actor answers method and timer callbacks only for methods declared on an interface marked
  `#[\Dapr\Actors\Attributes\ActorInterface]`; any other name answers `404 ERR_ACTOR_NOT_FOUND`.
- Values are JSON-encoded and hydrated from declared types, without a configurable serializer.
- State saves and transaction upserts with an ETag use first-write concurrency; `configuration->unsubscribe()` returns
  true only for a confirmed `{"ok":true}`; actor client calls reject empty, `.` and `..` path segments.
- State, actor state and transactional state reject writes that would be lost, and failed state writes throw.
- The package depends only on Guzzle and PSR interfaces; containers, frameworks and gRPC are optional.

### Removed

- `Dapr\App`, its router, php-di configuration keys and route parameter injection.
- The deprecated 1.x clients and helpers: `Dapr\DaprClient`, `Dapr\Client`, `DaprClientBuilder`, `SecretManager`,
  `PubSub\Publish`, `PubSub\Subscriptions`, `StateManagerOld`, `TransactionalStateOld`.
- The actor proxy generators and the `#[DaprType]` attribute.
- The serialization and deserialization framework and `Dapr\Formats`.
