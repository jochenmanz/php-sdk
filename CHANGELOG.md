# Changelog

All notable changes to this project are documented here. The project follows [Semantic Versioning](https://semver.org/).

## 2.0.0 (unreleased)

HTTP-only 2.0 release. Upgrading from 1.x requires code changes; see
[UPGRADE-2.0.md](UPGRADE-2.0.md).

### Added

- **Building apps**
  - `#[Subscription('pubsub', 'orders')]` on a `TopicHandler` class declares its topics. Register the class with
    `DaprAppBuilder::subscriber()` or `AppCallbacks::subscriber()`, by its name under `dapr.subscriptions` in Laravel;
    Symfony subscribes autoconfigured services by themselves.
  - `dataAs(Order::class)` on `TopicEvent`, `InvocationEvent`, `JobEvent` and `BindingEvent` builds the payload as a
    class, and throws `MalformedPayload` when it does not fit; an invoked method then answers `400`.
  - `Dapr\Testing\FakeSidecar`, an in-memory sidecar for unit tests.
  - `invocations` in the Symfony and Laravel configuration: `DaprAppHandler` serves the methods other apps invoke, so
    `APP_API_TOKEN` protects them like every other callback.
  - `ConnectionFailed`, a `SidecarUnavailable` for a request of which nothing was sent in any attempt.
  - `ActorConfig(keepActive: true)`, `keep_active` in Symfony and Laravel, keeps actors in memory between turns.
  - A [deployment guide](docs/deployment.md), and a skill for AI coding agents in `resources/boost/skills`.
- **Client & transport**
  - `DaprClient::create()` builds a complete client without a container, with a 60 s default timeout, 5 s connect
    timeout, opt-in retries of idempotent calls (never service invocation, actor calls, output bindings, or
    configuration register/unsubscribe), debug call logging, and a replaceable `SidecarTransport` (`GuzzleTransport` by
    default) for easy test fakes.
  - `SidecarConfig` reads `DAPR_HTTP_ENDPOINT`, `DAPR_HTTP_PORT` and
    `DAPR_API_TOKEN`.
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
    status and `errorCode`; `SidecarUnavailable` reports unreachable sidecars.
- **Building blocks**
  - Jobs (`schedule`, `get`, `delete`, typed `Job` and `JobFailurePolicy`), cryptography (`encrypt`, `decrypt`,
    `encryptStream`, `decryptStream`), conversation (`converse`, `ConversationMessage`, `ConversationResponse`),
    distributed lock (`lock`, `unlock`, `UnlockStatus`), metadata (`get`, `set`), sidecar (`isHealthy`,
    `awaitSidecarStarted`, `shutdown`, `createShutdownHandler`), state queries, `delete` of several keys (with conditional
    `DeleteTransactionRequest`), `getBulk` (`BulkStateItem`), and bulk pub/sub publishing.
  - Service invocation: `$client->invoke->invoke()` returns the decoded body; `invokeMethod()`
    accepts `HttpMethod`, query parameters, content type and stream bodies; `DaprAppBuilder::invocation()` serves
    invoked methods.
  - Pub/sub routing rules (`Subscription::$rules`, `RoutingRule`).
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
  - `WorkflowWorker` runs workflows and activities written in PHP, with retries, timers, child workflows, external events,
    fan-out and continue-as-new. It works in its own process or hands the work to the app's web server
    (`DaprAppBuilder::workflows()`). Symfony and Laravel configure `workflows` and `activities` and serve them with
    `dapr:workflows`. It uses gRPC and needs neither a PHP extension nor another package.
  - `SidecarConfig` reads `DAPR_GRPC_ENDPOINT` and `DAPR_GRPC_PORT`; `GrpcException` carries the status of a failed gRPC call.
  - HTTP workflow lifecycle management (`$client->workflow`: `scheduleNewWorkflow`, `waitForWorkflowStart`,
    `waitForWorkflowCompletion`, `getWorkflowState`, `raiseEvent`, `suspendWorkflow`, `resumeWorkflow`,
    `terminateWorkflow`, `purgeWorkflow`).
- **Documentation**
  - Split documentation into focused guides under `docs/` with `readme.md` as the landing page.
  - `docs/concurrency.md` collects Fiber concurrency in one guide: `Concurrent::all()`, `Concurrent::race()` and
    `delay()`, cancellation with `TaskCancelled`, the calls that still block a group, `Concurrent::capture()` /
    `Context::run()`, and driving the scheduler from a host event loop.

### Fixed

- Opt-in retries (`DaprClient::create(retries: n)`) now also repeat idempotent calls whose connection was dropped or
  timed out before any response, as documented. Before, only refused connections were retried. Responses that timed
  out while arriving, non-idempotent calls, and effectful calls (including service invocations selected via
  `/v1.0/invoke/`, the `dapr-app-id` header, or Basic Auth username `dapr-app-id`) are never retried; other Basic Auth
  credentials (such as proxy auth on a metadata `GET`) still retry.

- A sidecar answer of the wrong shape (a JSON scalar where an object is documented, a non-boolean `success` of
  `lock()`) throws `MalformedResponse` (a `DaprException` carrying the status and body) instead of a bare `\TypeError`.
  This covers configuration reads, actor reminders, secrets, jobs, conversations, lock and the alpha search and vector
  APIs. A cache file of the file-based actor cache that holds no JSON object is discarded like a corrupt one instead of
  throwing a `\TypeError`. Every remaining bare `\RuntimeException` or `\TypeError` thrown for a runtime failure now
  implements `DaprThrowable`, so one `catch (DaprThrowable)` covers it: `FileCache` and `FileWriter` throw
  `CacheFailure` (still a `\RuntimeException`).

- The remaining handlers check their answers too: a workflow state with an unreadable time, sidecar metadata, a state
  query, a bulk publish report or an actor reminder with a field of the wrong type throws `MalformedResponse`, not a
  `\TypeError` or a date parser's exception.
- `getReminder()` reads a reminder that was registered for an RFC 3339 time, as other SDKs can do; its `dueTime` is the
  time left. It used to throw. A reminder callback that carries such a time is delivered as well, and one with an
  unreadable `dueTime` or `period` answers `400` instead of `500`. Go durations such as `0`, `+5s` and `.5s` are read too.
- `ActorState` treats only public instance properties as state. Assigning a protected or private property from outside
  the class saved it to the state store, and a state class with a public static property could not be activated.
- An `HttpException` thrown inside an actor turn (`MalformedRequest`, `Unauthorized`) answers `500` like any other
  failed turn, instead of the `400` or `401` of a bad callback.
- A response middleware that throws gives `500 ERR_CALLBACK_FAILED`; the exception used to leave `DaprAppHandler`.
- `DaprAppBuilder::invocation()` accepts its `httpMethods` in any case. Lower-case methods were registered but never
  matched.
- `DaprCachePool`: an invalid key throws an exception that implements PSR-6's `InvalidArgumentException`, and a key with
  a trailing newline is invalid; `expiresAfter()` accepts zero and negative values instead of failing; saving an expired
  item deletes its key, where it was stored with a TTL of 0, which Redis keeps forever.
- `Topic::publish()` no longer passes the event to the logger.
- `CloudEvent::validate()` returns false for an event without an `id`, `source` or `type` instead of raising an `\Error`.

### Changed

- An actor leaves memory after each outermost turn, unless `keepActive` is set. It used to stay, so with several
  long-running workers each kept its own copy and could overwrite another worker's changes.
- `ActorConfig` refuses `FileCache` for reentrant actors: a reentrant call in another process could commit a value that the
  outer turn then replaced in the shared file with the older one it had read.
- `FileCache` drops an actor's file at the first uncommitted change and writes it again after a confirmed commit. A commit
  whose answer was lost left a stale file for the next process.
- When the proxy cache directory cannot be used safely, actor proxies go to the private per-user directory; that used to
  fail every `ActorProxy::get()`. A stock Symfony app in debug mode, whose cache everyone may write to, was such a case.
- `GET /healthz` needs no `APP_API_TOKEN`. The sidecar's app health check sends none, so with both enabled the app never
  became healthy and received nothing.
- A fraction for an `int` property is refused with an `\InvalidArgumentException` when a class is built from JSON. PHP cut
  `1.5` down to `1`.
- `SidecarConfig` finds the `DAPR_*` variables in `$_SERVER` and `$_ENV` as well, after the process environment, as
  `TokenAuth` does for `APP_API_TOKEN`. A `DAPR_API_TOKEN` that only a framework's `.env` loader set was ignored. PHP copies the shell's variables into `$_SERVER`, so `putenv()`
  alone no longer unsets one that the process inherited.
- A transaction operation with a consistency but no ETag sends the consistency level, with `last-write`; it used to be
  dropped. This includes the `#[StateStore]` consistency of a `TransactionalState`.
- With `retries`, a delete that carries an ETag is retried only after a `503`, no longer when its answer was lost: the
  first call may have worked, and the repeat could report a conflict that never was.
- `StateManager::loadObject()` and `saveObject()` refuse a `TransactionalState` whose transaction is open (from
  `begin()` until `commit()` ends) with `IllegalStateTransition`: such a load would stage writes, and such a save would
  bypass the transaction.
- Every handler reports a sidecar answer it cannot decode, or of the wrong shape, as `MalformedResponse`, never a bare
  `JsonException`. An output binding's answer that is not JSON is returned as is.
- Request metadata is sent as a string map: a bool, int or float value is sent as its text (`"60"`, `"true"`), in
  bodies and in `metadata.*` query parameters alike.
- `TokenAuth` takes the app API token as a constructor argument, and otherwise finds `APP_API_TOKEN` in `getenv()`,
  `$_SERVER` or `$_ENV`.
- `awaitSidecarStarted()` probes at least once and does not pause after its last probe.
- A workflow wait accepts `INF` as its timeout and refuses `NAN`.
- Actor intervals are normalized from the interval's own fields, so a 45-day interval works and a day across a clock
  change stays 24 hours; a negative interval throws `InvalidArgumentException`.
- `InvocationEvent` carries the route's `{placeholder}` values in `parameters`.
- A sidecar answer whose body did not complete (it timed out after the headers arrived) is a `DaprException` with the
  answer's status, not `SidecarUnavailable`: the sidecar was reached and may have acted.
- `isset()` on an undeclared `ActorState` property is `false`, and `unset()` of one throws `InvalidArgumentException`.
- `PubSubHandler::publish()` (and `Topic::publish()`) sends a string as is when the content type is not JSON, such as
  `text/plain` or `application/octet-stream`; it used to JSON-encode it into a quoted string.
- The Symfony bundle and the Laravel provider register the sidecar's Guzzle client under its own id,
  `dapr.http_client` (`DaprServiceProvider::HTTP_CLIENT`), instead of `GuzzleHttp\Client` and
  `GuzzleHttp\ClientInterface`. That client adds `DAPR_API_TOKEN` to every request, so an app service that had a
  Guzzle client injected for another host could send the token there.
- Internal structure only, no public-API change: the alpha vector, search and state handlers share
  `Handlers\Internal\AlphaRequest` and `AllOrNone`, and they and the conversation and jobs handlers build optional
  body fields through `Handlers\Internal\RequestFields`; the Laravel bridge moves provider helpers into
  `HttpClientFactory` and `ProviderSettings`; the Symfony bridge extracts `ActorConfiguration`, and `DaprCachePool`
  moves its entry encoding and verification into `Cache\Internal\CacheEnvelope` and `Cache\Internal\ValueGraph`. All
  of these are `@internal`.
- The Laravel provider refuses a `dapr.client.timeout` or `connect_timeout` that is not a non-negative number and
  `retries` that are not a non-negative integer, instead of silently dropping the setting (a `null` timeout still
  means no limit).
- `DaprAppBuilder` passes its `logger()` to the default sidecar HTTP client, so per-call debug lines from the outbound
  client reach the app's logger (previously only the handlers and runtime did). Nothing changes with the default
  `NullLogger`.
- Actor registration (`ActorConfig`, `DaprAppBuilder::actors()`) rejects classes the runtime could never serve with an
  `InvalidArgumentException` naming the class: interfaces, classes that do not implement `Actor`, abstract classes, and
  remote interfaces whose methods declare more than one parameter (matching the proxy's one-argument rule). Previously
  these failed per request, or not at all.
- A delete with an ETag is sent with `concurrency: first-write`, as an upsert with an ETag already was, so the
  precondition is enforced even when last-write was requested. Applies to `StateHandler::delete()` and to
  `DeleteTransactionRequest` in transactions.
- `StateManager::saveObject()` and `TransactionalState::commit()` enforce spent-ETag checks in both write orders:
  - `saveObject()` refuses to resend ETags already spent by an earlier `saveObject()` or `commit()`, throwing
    `StaleObjectEtags` without sending a request unless an explicit last-write consistency is passed. Objects loaded
    without any ETags are not marked spent, so repeated untagged saves on a last-write store still succeed.
  - `TransactionalState::commit()` refuses to resend ETags already spent by `saveObject()` (throwing
    `StaleObjectEtags` without sending a request), and marks the snapshot spent after a successful commit only when at
    least one operation carried an ETag (committing only new, untagged properties leaves loaded ETags unspent).
- Laravel config validation errors now throw `InvalidArgumentException` naming the key, matching the Symfony bridge,
  instead of a `TypeError` from deep inside the provider.
- Requires PHP 8.5, Guzzle 8 and targets Dapr 1.19. Runtime dependencies are limited to Guzzle and PSR interfaces;
  containers and frameworks are optional.
- `DaprClient` groups calls by building block using short method names (`$client->state->save/get/delete/getBulk/transaction/query`,
  `$client->pubsub->publish`, `$client->secret->get/getBulk`, `$client->binding->send`, `$client->lock->lock/unlock`,
  `$client->invoke->invoke`, `$client->configuration->get`, `$client->jobs->schedule/get/delete`,
  `$client->metadata->get/set`, `$client->workflow->scheduleNewWorkflow/suspendWorkflow/raiseEvent`), with camelCase
  methods and named arguments throughout.
- Handlers take a `SidecarTransport` instead of a Guzzle client and a `PromiseHandler`.
- Exceptions moved to `Dapr\Exceptions` (1.x: `Dapr\exceptions`).
- Interfaces dropped the `I` prefix (`IActor` → `Actor`, base class `AbstractActor`; `IRequestMiddleware` /
  `IResponseMiddleware` → `RequestMiddleware` / `ResponseMiddleware`; `IActorReference` and `IManageState` removed in
  favor of `ActorReference` and `StateManager`).
- Actor state caches are public under `Dapr\Actors\Cache\` (`CacheInterface`, `FileCache`, `MemoryCache`).
- Hydration parameter renamed to `as` everywhere (replacing `asType`); values are JSON-encoded and hydrated from
  declared types (`JsonSerializable` / `fromArray()`).
- Consistency is now the `Dapr\Consistency\Consistency` enum.
- No client call silently hides failures: a write the sidecar rejects with `409 Conflict` because an ETag no longer matches throws
  `EtagConflict`, any other failure throws `DaprException`; `state->save()` takes `StateItem`s, `state->get()` returns
  one, and `metadata->set()` returns `void` and throws; `metadata->get()` never returns `null`; `invoke->invoke()` decodes JSON responses and throws `MalformedResponse` on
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
- A `Dapr-Api-Token` header passed to a single call (in any case) no longer replaces the configured `DAPR_API_TOKEN`;
  the configured token is always the one sent. Every client handler (state, secrets, pub/sub, workflow, bindings,
  configuration, lock, jobs, crypto, search, vector, ...) now rejects an empty, `.` or `..` store, key, topic or
  instance identifier with `InvalidArgumentException` before any request, as actor calls already did, and
  `invoke()` rejects an empty method name or one with a `.` or `..` segment. The retry policy judges the normalised path
  and `dapr-app-id` invocation headers/Basic Auth credentials, so a dot segment, doubled slash, or header-targeted
  service invocation cannot be retried.
- Workflow payloads (inputs, outputs, event data) encode fixed `DateInterval`s as ISO 8601 duration strings (normalizing
  all-negative components to a leading `-`) so the hydrator reads them back into typed `DateInterval` parameters, where
  previously `json_encode()` serialized their raw internal properties. Relative date-string intervals
  (`DateInterval::createFromDateString()`) and mixed-sign intervals throw `JsonException` instead of encoding a zero or
  unhydratable string; non-`DateInterval` values encode as before.
- `DaprCachePool` with a `serializationKey` treats an entry without the versioned, signed envelope (no `codec`, or a
  signature that does not verify) as a cache miss instead of returning its raw value: an unsigned entry cannot be
  authenticated, and anyone able to write to the state store could plant one. Entries written before the envelope
  existed are therefore recomputed once and saved again signed. Without a key, codec-less legacy entries are still read.

### Removed

- `Dapr\App`, its router, php-di configuration keys and route parameter injection, including the
  `Dapr\Attributes\FromBody` attribute.
- Deprecated 1.x classes: `Dapr\DaprClient`, `Dapr\Client`, `DaprClientBuilder`, `SecretManager`, `PubSub\Publish`,
  `PubSub\Subscriptions`, `StateManagerOld`, `TransactionalStateOld`.
- Legacy actor proxy generators and the `#[DaprType]` attribute.
- `Dapr\Client\DaprResponse`, which nothing returned.
- The configurable serialization/deserialization framework and `Dapr\Formats`.
- Config keys that nothing read: `grpc_port` and `log_level` (Symfony `dapr` config and Laravel `config/dapr.php`), and
  `state.default_store`. Ports come from `DAPR_*` environment variables through `SidecarConfig`. Remove these keys from
  existing configuration: Symfony rejects them as unrecognized options, and Laravel no longer publishes them.
