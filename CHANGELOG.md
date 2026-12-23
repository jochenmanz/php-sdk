# Changelog

All notable changes to this project are documented here. The project follows [Semantic Versioning](https://semver.org/).

## 2.0.0 (unreleased)

HTTP-only 2.0 release. Upgrading from 1.x requires code changes; see
[UPGRADE-2.0.md](UPGRADE-2.0.md).

### Added

- **Types for editors and static analysis**
  - A call with `as:` returns the named type instead of `mixed`: state, service invocation, actor calls and state, jobs,
    output bindings, workflow input, output and history. `StateItem` and `BindingResponse` are generic.
    `StateManager::get()` accepts `as` too.
  - Workflows: `callActivity()`, `callChildWorkflow()` and `waitForExternalEvent()` accept `as`, `Task` is generic, and
    `yield from $task->await()` returns the result with its type. `ActivityContext::getInput()` accepts `as` too.
  - A value that does not fit `as` throws an `InvalidArgumentException`. Before, a raw type such as `int` returned any
    value unchanged, `invoke()` and output bindings returned a text response as a string even when a class was asked for,
    and an array that is no date became the current time. Raw types are now converted like constructor parameters (`"2"`
    becomes `2`). The default of `as` is `mixed` everywhere, which returns the same values as before.
- **Building apps**
  - `#[Subscription('pubsub', 'orders')]` on a `TopicHandler` class declares its topic subscriptions. Register the class
    with `DaprAppBuilder::subscriber()`, or by class name under `dapr.subscriptions` in
    Laravel; Symfony subscribes autoconfigured services automatically.
  - `dataAs(Order::class)` on `TopicEvent`, `InvocationEvent`, `JobEvent` and `BindingEvent` hydrates the payload into
    the given class and throws `MalformedPayload` when it does not match; an invoked method responds with `400`.
  - `Dapr\Testing\FakeSidecar`, an in-memory sidecar for unit tests.
  - `invocations` in the Symfony and Laravel configuration: `DaprAppHandler` serves invoked methods, so `APP_API_TOKEN`
    protects them like every other callback.
  - `ConnectionFailed`, a `SidecarUnavailable` subtype thrown when no bytes were sent on any attempt.
  - `ActorConfig(keepActive: true)` (`keep_active` in Symfony and Laravel) keeps actors in memory between turns.
  - A [deployment guide](docs/deployment.md) and a skill for AI coding agents in `resources/boost/skills`.
- **Client & transport**
  - `DaprClient::create()` builds a client without a container, with a 60 s default timeout, a 5 s connect timeout,
    opt-in retries for idempotent calls (never service invocation, actor calls, output bindings, or configuration
    register/unsubscribe), debug request logging, and a replaceable `SidecarTransport` (`GuzzleTransport` by default).
  - `SidecarConfig` reads `DAPR_HTTP_ENDPOINT`, `DAPR_HTTP_PORT` and
    `DAPR_API_TOKEN`.
  - Typed promises: every private request builder declares `@return PromiseInterface<T>`.
  - Fiber concurrency: `Concurrent::all()` runs closures concurrently and returns their results under the original
    keys; `Concurrent::race()` returns the first successful result and cancels the remaining tasks and their descendants
    with `TaskCancelled` (a failure before any success is rethrown; the `TaskCancelled` message now reads
    "...because another task in its group settled first." for both `all()` and `race()`). The first failure in an
    `all()` group cancels its siblings and their descendants with `TaskCancelled`. Client methods suspend the calling
    task instead of blocking. `Concurrent::capture()` and `Context::run()` propagate the actor reentrancy token into
    fibers created outside the SDK. `DaprHttpClient` owns and polls its cURL handle (`selectTimeout`, 0.02 s). All
    HTTP building-block handlers are converted: no `...Async` methods remain. `Concurrent::delay()` pauses a task
    without blocking siblings (it rejects negative, infinite, NaN or unrepresentable durations with
    `InvalidArgumentException`), and `workflow->waitForStart()`, `workflow->waitForCompletion()` and
    `sidecar->awaitStarted()` use it. `bulk` publishing throws a `DaprException` for failures without a per-entry
    report; `unsubscribe()` throws on error responses instead of returning `false`; a workflow state without a timestamp is rejected; `isHealthy()`
    propagates cancellation and the shutdown handler logs errors instead of throwing. `DaprLockStore` rejects an acquire
    (with `LockAcquiringException`, not `LockConflictedException`) or release of a key with a pending acquisition,
    across equivalent store instances, and a late release response no longer removes a lease acquired in the meantime.
    `jobs->get()` throws a `DaprException` when a job does not exist (Dapr 1.19 reports HTTP 500 with
    `DAPR_SCHEDULER_GET_JOB`) and returns `null` only on a successful empty response. Caller-supplied hydration (`$as`
    classes with `fromArray()` or a constructor) runs in the calling task after suspension resolves, so it sees that
    task's actor reentrancy token. A PSR-7 body passed to `invoke()` or `invokeMethod()` is sent synchronously.
    `actor->saveState()` returns `void` and throws a `DaprException` unless the sidecar returns `204`;
    `actor->getState()` throws a `DaprException` with the HTTP status on unexpected responses;
    `actor->invoke()` rejects parameters on `GET` and `DELETE` instead of silently dropping them.
    `actor->createReminder()`, `deleteReminder()`, `createTimer()` and `deleteTimer()`, and the
    actor's `createReminder()`, `deleteReminder()`, `createTimer()` and `deleteTimer()`, return `void` and throw a
    `DaprException` unless the sidecar returns `204`, instead of returning a `bool`.
  - Concurrency hardening: an empty or ID-less bulk failure report throws instead of being treated as success; an
    `ActorState` in the middle of a commit rejects writes, rollbacks and saves with `IllegalStateTransition` while
    keeping property reads blocking; cancellation during an actor's `onActivation()` propagates as `TaskCancelled`
    instead of `NotFound`; streamed entry points (`binaryStore->getStream()`, `crypto->encryptStream()`,
    `decryptStream()`) and stream bodies passed to `binaryStore->set()` block; `TaskCancelled::$orphanedSubscription`
    carries any configuration subscription whose registration succeeded just before cancellation and could not be
    unsubscribed; `SidecarHandler::awaitStarted()` polls through the protected `probeHealth()` hook.
  - Host loop adapters `Dapr\Bridge\Amp\HostLoop`, `Dapr\Bridge\React\HostLoop` and `Dapr\Bridge\Swoole\HostLoop` suspend
    a top-level `Concurrent::all()` on the host's loop and pump the scheduler from its timer instead of blocking it.
    Host libraries remain optional (`suggest`); `examples/{amp,react,swoole}` demonstrate the adapters.
    `Dapr\Concurrency\HostDriver` connects any other event loop.
  - Unified error contract: every SDK exception implements `Dapr\Exceptions\DaprThrowable`; `DaprException` carries the
    HTTP status and `errorCode`; `SidecarUnavailable` reports unreachable sidecars.
- **Building blocks**
  - Jobs (`schedule`, `get`, `delete`, typed `Job` and `JobFailurePolicy`), cryptography (`encrypt`, `decrypt`,
    `encryptStream`, `decryptStream`), conversation (`converse`, `ConversationMessage`, `ConversationResponse`),
    distributed lock (`lock`, `unlock`, `UnlockStatus`), metadata (`get`, `set`), sidecar (`isHealthy`,
    `awaitStarted`, `shutdown`, `createShutdownHandler`), state queries (`StateQueryFilter::equals()`,
    `in()`, `allOf()` and `anyOf()`), `delete` of several keys (with conditional
    `DeleteTransactionRequest`), `getBulk` (`BulkStateItem`), and bulk pub/sub publishing.
  - Service invocation: `$client->invoke->invoke()` returns the decoded body; `invokeMethod()`
    accepts `HttpMethod`, query parameters, content type and stream bodies; `DaprAppBuilder::invocation()` serves
    invoked methods.
  - Pub/sub routing rules (`Subscription::$rules`, `RoutingRule`).
  - Configuration subscriptions matching Dapr 1.19 over HTTP: `configuration->register()` returning
    `ConfigurationSubscription`, `unsubscribe()`, and `Dapr\AppCallback\ConfigurationReceiver`
    delivering typed `ConfigurationUpdate`s.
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
  - A call nests into a running turn only if it carries the reentrancy token of that turn. Others get `503 ERR_ACTOR_BUSY`,
    so a turn that Dapr has given up on can no longer mix with the next one.
  - Actors can read their timers and reminders with `getTimer()`, `listTimers()` and `listReminders()`; `ActorHandler`
    offers the same outside the actor. `getReminder()` returns `null` for a missing reminder instead of throwing.
  - `ActorWorker` hosts actors over a gRPC stream in a process without a web server, using the actors and settings of the
    app handler. Symfony and Laravel run it with `dapr:actors`.
- **Configuration**
  - `ConfigurationWorker` passes the current values of a configuration store and every later change to a callback in a
    long-running process, over a gRPC stream. It also compares the store with the
    applied values regularly, because Dapr does not report every change.
- **Pub/sub**
  - `TopicWorker` receives events over gRPC streams in a process without a web server, using the subscriptions and handlers
    of the app handler. Symfony and Laravel run it with `dapr:topics`.
- **Workflows**
  - `WorkflowWorker` runs workflows and activities written in PHP, with retries, timers, child workflows, external
    events, fan-out and continue-as-new. It runs either in-process or by dispatching work items to the app's web server
    (`DaprAppBuilder::workflows()`). Symfony and Laravel configure `workflows` and `activities` and run them with
    `dapr:workflows`. Communication uses gRPC and requires neither a PHP extension nor an extra package.
  - `Dapr\Testing\WorkflowTester` runs workflows in unit tests without Dapr, with fake activities, events and time.
  - `callActivity()` and `callChildWorkflow()` can run in another app (`appId`), and
    `WorkflowContext::scheduleNewWorkflow()` starts a workflow without waiting for it.
  - Workflows can change while instances are running: `WorkflowContext::isPatched()` guards a change, and
    `Registry::versionedWorkflow()` registers several versions. `callChildWorkflow()` no longer has a `version` argument:
    Dapr never passed it on. An instance whose code is missing gets the status
    `STALLED`, which Dapr 1.19 reports as `UNKNOWN`.
  - `$client->workflow->getHistory()`, `rerun()`, `rerunWithInput()` and `listInstanceIds()`, `$client->jobs->list()` and
    `deleteByPrefix()`, and `$client->actor->deleteReminders()`. Dapr offers these only over gRPC; the client uses
    it for them alone, through the replaceable `RpcTransport`. `FakeSidecar::respondToRpc()` stubs them.
  - `SidecarConfig` reads `DAPR_GRPC_ENDPOINT` and `DAPR_GRPC_PORT`; `GrpcException` carries the status of a failed gRPC call.
  - HTTP workflow lifecycle management (`$client->workflow`: `schedule`, `waitForStart`, `waitForCompletion`,
    `getState`, `raiseEvent`, `suspend`, `resume`, `terminate`, `purge`).
- **Documentation**
  - Split documentation into focused guides under `docs/` with `readme.md` as the landing page.
  - `docs/concurrency.md` collects Fiber concurrency in one guide: `Concurrent::all()`, `Concurrent::race()` and
    `delay()`, cancellation with `TaskCancelled`, the calls that still block a group, `Concurrent::capture()` /
    `Context::run()`, and driving the scheduler from a host event loop.

### Fixed

- An entry of `publishBulk()` that is retried with its `originalMessage` keeps its metadata.
- Opt-in retries (`DaprClient::create(retries: n)`) now also repeat idempotent calls whose connection was dropped or
  timed out before any response, as documented. Before, only refused connections were retried. Responses that timed
  out while arriving, non-idempotent calls, and effectful calls (including service invocations selected via
  `/v1.0/invoke/`, the `dapr-app-id` header, or Basic Auth username `dapr-app-id`) are never retried; other Basic Auth
  credentials (such as proxy auth on a metadata `GET`) still retry.

- Malformed sidecar responses (such as a JSON scalar where an object is expected, or a non-boolean `success` from
  `lock()`) now throw `MalformedResponse` (a `DaprException` carrying the status and body) instead of a bare
  `\TypeError`. This covers configuration reads, actor reminders, secrets, jobs, conversations, lock and the alpha
  search and vector APIs. A file-based actor cache file that does not contain a JSON object is discarded as corrupt
  instead of throwing a `\TypeError`. Every remaining bare `\RuntimeException` or `\TypeError` thrown for a runtime
  failure now implements `DaprThrowable`, so a single `catch (DaprThrowable)` handles it: `FileCache` and `FileWriter`
  throw `CacheFailure` (still a `\RuntimeException`).

- The remaining handlers validate their responses too: a workflow state with an invalid timestamp, sidecar metadata, a
  state query, a bulk publish report or an actor reminder with a field of the wrong type throws `MalformedResponse`
  instead of a `\TypeError` or date-parser exception.
- `$client->jobs->get()` returns the job's data itself. It used to return the protobuf envelope that Dapr wraps around it
  (`{"@type": ..., "value": ...}`).
- `getReminder()` parses reminders registered with an RFC 3339 timestamp, as other SDKs do; its `dueTime` is the
  remaining time. Previously it threw. Reminder callbacks carrying RFC 3339 timestamps are delivered as well, and
  unreadable `dueTime` or `period` values respond with `400` instead of `500`. Go duration formats such as `0`, `+5s`
  and `.5s` are supported too.
- `ActorState` treats only public instance properties as state. Previously, assigning a protected or private property
  from outside the class persisted it to the state store, and a state class with a public static property could not be
  activated.
- An `HttpException` thrown inside an actor turn (`MalformedRequest`, `Unauthorized`) responds with `500` like any other
  failed turn, instead of the `400` or `401` used for a malformed callback.
- A response middleware that throws returns `500 ERR_CALLBACK_FAILED`; previously the exception escaped
  `DaprAppHandler`.
- `DaprAppBuilder::invocation()` accepts `httpMethods` in any case. Lowercase methods were previously registered but
  never matched.
- `DaprCachePool`: invalid keys throw an exception implementing PSR-6's `InvalidArgumentException`, and keys with a
  trailing newline are rejected; `expiresAfter()` accepts zero and negative values instead of failing; saving an expired
  item deletes its key rather than storing it with a TTL of 0 (which Redis treats as persistent).
- `Topic::publish()` no longer passes the event to the logger.

- The API tokens, the workflow secret and the cache serialization key no longer show up when an object of the SDK, or a
  `DaprException`, is dumped or, for `SidecarConfig`, encoded as JSON.
- The gRPC client copes with broken input: a peer that never stops sending no longer exhausts the memory, one that
  ignores the flow-control window loses its connection, and a message with too many nested levels throws instead of
  crashing PHP.

### Changed

- PHP names use camelCase throughout: `CloudEvent::$dataContentType`, `$traceId` and `$pubsubName`,
  `Subscription::$pubsubName`. The JSON has not changed.
- `CloudEvent` takes its attributes in the constructor, which rejects an empty `id`, `source` or `type`, and is read-only.
  `validate()` and `$spec_version` are gone.
- A request without an ETag has `null` as its ETag: `UpsertTransactionRequest` and `DeleteTransactionRequest` take
  `StateItem::$etag` as it is. `StateItem::$consistency` is `null` for the default of the store.
- `RequestMiddleware::request()` takes and returns a `ServerRequestInterface`.
- Actors are evicted from memory after each outermost turn unless `keepActive` is set. Previously they remained active,
  so multiple long-running workers could each hold a stale copy and overwrite one another's changes.
- `ActorConfig` rejects `FileCache` for reentrant actors: a reentrant call in another process could commit a value that
  the outer turn would then overwrite in the shared file with the older value it had read.
- `FileCache` deletes an actor's cache file on the first uncommitted write and recreates it after a confirmed commit.
  Previously, a commit whose response was lost left a stale file for the next process.
- When the proxy cache directory cannot be used safely, actor proxies fall back to the private per-user directory;
  previously every `ActorProxy::get()` call failed. A stock Symfony app in debug mode, whose cache directory is
  world-writable, triggered this case.
- `GET /healthz` no longer requires `APP_API_TOKEN`. The sidecar's app health check sends no token, so enabling both
  previously prevented the app from becoming healthy and receiving callbacks.
- A fractional value for an `int` property throws `\InvalidArgumentException` when hydrating from JSON. Previously PHP
  truncated `1.5` to `1`.
- `SidecarConfig` checks `$_SERVER` and `$_ENV` in addition to the process environment, matching `TokenAuth` for
  `APP_API_TOKEN`. Previously, a `DAPR_API_TOKEN` set only by a framework's `.env` loader was ignored. Because PHP copies
  shell variables into `$_SERVER`, `putenv()` alone no longer unsets an inherited variable.
- A transaction operation with a consistency level but no ETag now sends that consistency level with `last-write`;
  previously it was dropped. This includes the `#[StateStore]` consistency on a `TransactionalState`.
- With `retries`, a delete carrying an ETag is retried only on `503`, never when its response was lost: the first
  request may have succeeded, and retrying could report a spurious conflict.
- `StateManager::loadObject()` and `saveObject()` reject a `TransactionalState` whose transaction is open (from
  `begin()` until `commit()` finishes) with `IllegalStateTransition`: loading would stage writes, and saving would
  bypass the transaction.
- Every handler reports an undecodable or malformed sidecar response as `MalformedResponse`, never a bare
  `JsonException`. An output binding's non-JSON response is returned as is.
- Request metadata is sent as a string map: bool, int and float values are serialized as strings (`"60"`, `"true"`), in
  both request bodies and `metadata.*` query parameters.
- `TokenAuth` accepts the app API token as a constructor argument, falling back to `APP_API_TOKEN` in `getenv()`,
  `$_SERVER` or `$_ENV`.
- `sidecar->awaitStarted()` probes at least once and does not sleep after its final probe.
- Workflow wait timeouts accept `INF` and reject `NAN`.
- Actor intervals are normalized from their own fields, so a 45-day interval works and a day across a DST transition
  remains 24 hours; negative intervals throw `InvalidArgumentException`.
- `InvocationEvent` exposes the route's `{placeholder}` values in `parameters`.
- A response whose body times out after headers arrive throws `DaprException` with the response status, not
  `SidecarUnavailable`: the sidecar was reached and may have already acted.
- `isset()` on an undeclared `ActorState` property returns `false`, and `unset()` throws `InvalidArgumentException`.
- `PubSubHandler::publish()` (and `Topic::publish()`) sends string payloads verbatim for non-JSON content types such as
  `text/plain` or `application/octet-stream`; previously they were JSON-encoded into quoted strings.
- `PubSubHandler::publish()` and `publishBulk()` send a `CloudEvent` as `application/cloudevents+json`, as
  `Topic::publish()` does. They sent it as `application/json`, which made Dapr wrap it into a second CloudEvent. An
  entry of `publishBulk()` can still name its own `contentType`, and a `CloudEvent` can be passed without an envelope.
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
- Requires PHP 8.5, Guzzle 8.8.1 and `ext-ctype` (which Guzzle uses without declaring it), and targets Dapr 1.19.
  Runtime dependencies are limited to Guzzle and PSR interfaces; containers and frameworks are optional.
- `DaprClient` groups calls by building block with short method names (`$client->state->save/get/delete/getBulk/transaction/query`,
  `$client->pubsub->publish`, `$client->secret->get/getBulk`, `$client->binding->send`, `$client->lock->lock/unlock`,
  `$client->invoke->invoke`, `$client->configuration->get`, `$client->jobs->schedule/get/delete`,
  `$client->metadata->get/set`, `$client->workflow->schedule/suspend/raiseEvent`), using camelCase
  methods and named arguments throughout.
- Handlers take a `SidecarTransport` instead of a Guzzle client.
- Exceptions moved to `Dapr\Exceptions` (1.x: `Dapr\exceptions`).
- Interfaces dropped the `I` prefix (`IActor` → `Actor`, base class `AbstractActor`; `IRequestMiddleware` /
  `IResponseMiddleware` → `RequestMiddleware` / `ResponseMiddleware`; `IActorReference` and `IManageState` removed in
  favor of `ActorReference` and `StateManager`).
- Actor state caches are public under `Dapr\Actors\Cache\` (`CacheInterface`, `FileCache`, `MemoryCache`).
- `invoke->invokeMethod()` names its HTTP headers `headers` (1.x: `metadata`) and accepts the app ID as a string.
- Hydration parameter renamed to `as` everywhere (replacing `asType`, and `dataType` of `binding->send()`); values are JSON-encoded and hydrated from
  declared types (`JsonSerializable` / `fromArray()`).
- Consistency is now the `Dapr\Consistency\Consistency` enum, also in the `#[StateStore]` attribute, which took a string.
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
- `DaprCachePool` with a `serializationKey` treats entries without the versioned, signed envelope (missing `codec` or
  invalid signature) as cache misses instead of returning their raw value: unsigned entries cannot be authenticated and
  could be planted by anyone with write access to the state store. Pre-envelope entries are recomputed once and saved
  signed. Without a key, codec-less legacy entries are still read.

### Removed

- `Dapr\App`, its router, php-di configuration keys and route parameter injection, including the
  `Dapr\Attributes\FromBody` attribute.
- Deprecated 1.x classes: `Dapr\DaprClient`, `Dapr\Client`, `DaprClientBuilder`, `SecretManager`, `PubSub\Publish`,
  `PubSub\Subscriptions`, `StateManagerOld`, `TransactionalStateOld`.
- Legacy actor proxy generators and the `#[DaprType]` attribute.
- `Dapr\Actors\ActorRuntime` from the public API. `DaprAppBuilder` creates the runtime.
- `Dapr\Client\DaprResponse`, which nothing returned.
- The configurable serialization/deserialization framework and `Dapr\Formats`.
- Config keys that nothing read: `grpc_port` and `log_level` (Symfony `dapr` config and Laravel `config/dapr.php`), and
  `state.default_store`. Ports come from `DAPR_*` environment variables through `SidecarConfig`. Remove these keys from
  existing configuration: Symfony rejects them as unrecognized options, and Laravel no longer publishes them.
