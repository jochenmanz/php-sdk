# 001 App callback handler

Status: agreed design, ready for tickets. The open questions are decided; see "Decisions (2026-11-11)" at the end.
Base: `dapr/php-sdk@347fff3` on `feat/php-version-bump`, 2026-11-11.

## Problem

`dapr/php-sdk` is meant to be a framework-neutral Dapr SDK. Plain PHP, Symfony and Laravel apps should all get the
full set of building blocks without the core depending on a framework or container. The outbound side (`DaprClient`)
is mostly complete. The inbound side is not. The library cannot answer the HTTP calls the Dapr sidecar makes to the
app.

- `src/Routes/` holds four invokable handlers (actors, config, health, subscribe). URL matching, dispatch, error
  mapping and response serialization exist only in `examples/App.php` (namespace `Dapr\Examples`). That file depends
  on `nikic/fast-route`, `php-di/invoker` and `psr/http-server-middleware`. Since 347fff3 all three are `require-dev`
  only, so a library user cannot use `App` at all. `tests/integration/app.php` and every example depend on it.
- Nothing in the library receives pub/sub deliveries. That covers CloudEvent decoding, `SUCCESS`/`RETRY`/`DROP`
  responses and bulk subscribe. Input bindings and Jobs API callbacks are also missing.
- The Symfony bundle and the Laravel provider register services but no routes or controllers. A framework app cannot
  host actors or subscriptions without hand-written glue.
- The Symfony bridge has these defects, verified on 347fff3:
  - (a) `DaprExtension::configureActors` drops each actor's `type`. `ActorConfig` receives a list, so the actor
    types become `0, 1, …`.
  - (b) `Configuration` accepts integer timeouts and an array `reentrant_config`. `ActorConfig` expects
    `?DateInterval` and `?ReentrantConfig`, so setting any of them fails. The `reentrant_config` keys
    (`max_retries`, `min_interval_ms`) are not Dapr concepts.
  - (c) Found during design: `configurePubSub` calls `new Subscription(pubsubName: …, metadata: …)`. Neither name
    exists, so any configured subscription throws `Unknown named parameter $pubsubName`. `route` defaults to `null`,
    but `Subscription::$route` is a `string`.
  - (d) Found during design: `DaprBundle extends AbstractBundle`. `AbstractBundle::getContainerExtension()` returns a
    `BundleExtension`, not `DaprExtension`. In a real kernel no Dapr service is registered and a `dapr:` config block
    is rejected. `SymfonyActorWiringTest` registers `DaprExtension` by hand, so it does not catch this.
- The Laravel bridge has the same shape defects. `config('dapr.actors')` is documented as a list of
  `['class' => …, 'type' => …]` but goes to `ActorConfig` unchanged. Raw config values go to the `DateInterval` and
  `ReentrantConfig` parameters.

## Desired behaviour

### B1. One PSR-15 entry point

The library ships `Dapr\AppCallback\DaprAppHandler implements Psr\Http\Server\RequestHandlerInterface`. It answers
every sidecar-to-app call listed in B3. Hosts mount it in one of three ways:

- Plain PHP: build the handler (B6), create a `ServerRequest` from globals and emit the response.
- Symfony and Laravel: the bridges map the handler's routes to a controller that forwards to it (B7, B8).
- Any other PSR-15 stack: route the paths from `DaprAppHandler::routes()` to the handler.

Requests the handler does not own go to an optional fallback `RequestHandlerInterface`. Without a fallback they get
404. This is how a plain-PHP app serves its own routes, including service-invocation targets, next to the Dapr
callbacks.

### B2. Routing without a router dependency

The handler matches routes itself. Every route the handler serves is a `CallbackRoute`: one or more HTTP methods and a
path template whose placeholders are whole path segments in `{name}` form. Symfony and Laravel use the same syntax, so
the bridges can register routes directly from `routes()`.

- Path parameters are percent-decoded once. Actor IDs and job names may contain encoded characters.
- Matching is exact. There is no trailing-slash normalisation, and the query string is ignored. The one allowance is
  percent-encoding: a literal segment matches when it is equal after percent-decoding on both sides, so a route
  declared as `/t/a%3Ab` matches a request for `/t/a:b` and the reverse. Two registrations that differ only in that
  spelling are the same route (see the collision rule below).
- Literal routes such as `/dapr/config` take precedence over templated ones.
- If a path matches but the method does not, the request goes to the fallback when one exists. Otherwise the response
  is `405` with an `Allow` header. User routes on the same path as a topic route, such as `GET /orders` next to
  `POST /orders`, therefore keep working.
- Registering two handlers for the same method and path is a configuration error. So is registering over a reserved
  path (`/dapr/config`, `/dapr/subscribe`, `/healthz`, `/actors/…`, `/job/…`). Either one throws
  `InvalidArgumentException` when the handler is built, not when a request arrives.
- The routing table is computed once per handler instance. It must not be rebuilt on every request, which matters for
  long-running workers.

### B3. Dapr app-callback contract (Dapr 1.19)

The contract below was checked against the Dapr docs (v1.19) and the `dapr/dapr` source on `release-1.19` at
`3bd83f5` (2026-11-10). See Sources. "Exactly 200" means the sidecar treats any other 2xx as an error.

| Callback | Request from sidecar | Success response | Other responses the sidecar understands |
|---|---|---|---|
| Actor config | `GET /dapr/config` | `200`, JSON from `ActorConfig::jsonSerialize()` | non-200: "no config" |
| Actor method | `PUT /actors/{actorType}/{actorId}/method/{method}`, JSON body = argument | exactly `200`, JSON-encoded return value | `404`: permanent "method not found", not retried. Other: error to the caller. A `200` with header `X-DaprErrorResponseHeader` is an actor error. |
| Actor timer | `PUT /actors/{actorType}/{actorId}/method/timer/{timerName}`, body `{"callback","data","dueTime","period"}` | exactly `200` | as for method |
| Actor reminder | `PUT /actors/{actorType}/{actorId}/method/remind/{reminderName}`, body `{"data","dueTime","period"}` | exactly `200`, empty body | as for method |
| Actor deactivate | `DELETE /actors/{actorType}/{actorId}` | exactly `200` | anything else is logged by the sidecar, not retried |
| Health | `GET /healthz` (default `--app-health-check-path`) | any 2xx | anything else: unhealthy |
| Subscription discovery | `GET /dapr/subscribe` | `200`, JSON array of `{pubsubname, topic, route, metadata?, deadLetterTopic?, bulkSubscribe?{enabled, maxMessagesCount?, maxAwaitDurationMs?}}` | `404`: no subscriptions |
| Topic delivery | `POST {route}`, `Content-Type: application/cloudevents+json`, body = CloudEvent. Raw-payload subscriptions also arrive as a CloudEvent, with `data_base64`. | 2xx with `{"status":"SUCCESS"}`. An empty body or no `status` also counts as success. | 2xx `{"status":"RETRY"}`: redelivered. 2xx `{"status":"DROP"}`: dropped with a warning. Unknown status: retried. `404`: dropped. Other non-2xx: retried. |
| Bulk topic delivery | `POST {route}`, JSON `{id, type, topic, pubsubname, metadata, entries:[{entryId, event, contentType?, metadata}]}`. `event` is the CloudEvent object. For a raw subscription (`rawPayload` metadata) it is the payload bytes base64-encoded into a JSON string, and `contentType` is the publisher's content type, `application/octet-stream` when unset. | 2xx `{"statuses":[{"entryId","status"}]}` | Entries missing from `statuses` are retried. An empty or invalid 2xx body, or a non-2xx, retries the whole batch. `404` drops the whole batch. |
| Input binding probe | `OPTIONS /{route}` at sidecar startup, where route = binding name or the component's `route` metadata | 2xx or `405`: app accepts events | `404` or unreachable: app does not |
| Input binding event | `POST /{route}`, body = event data; binding metadata in headers | Exactly `200` = ack (another 2xx is accepted, but first counts as a failed attempt for the resiliency policy). The docs describe an optional JSON body with `state`/`to`/`data`/`concurrency`; the 1.19 HTTP path reads the body bytes but never acts on those fields (`send.go`: only the gRPC branch fills `AppResponse`, and it never fills `state`). | non-2xx: error, retried per resiliency |
| Job trigger | `POST /job/{jobName}`, `Content-Type: application/json`, body = job data (JSON of a `google.protobuf.Value`, else the trimmed raw bytes, still labelled `application/json`; empty when the job has no data). The sidecar appends the job name to the path unescaped. | 2xx | `404`: logged, not retried. Other: the trigger fails and the scheduler's failure policy decides about retries. |

Applies to all callbacks:

- When the sidecar runs with `APP_API_TOKEN`, every request carries `dapr-api-token`. That includes `/healthz`.
- `traceparent`, `tracestate` and `baggage` may be present.
- Actor callbacks carry `Dapr-Reentrancy-Id` when reentrancy is enabled. The app must forward it verbatim on every
  actor call it makes while handling that request. Without it, a reentrant call deadlocks behind the in-flight
  request until it times out.

### B4. What the handler does for each callback

- **Actors.** Behaviour matches today's `ActorRouteHandler` and `ActorRuntime`, with these corrections:
  - Every successful actor callback answers exactly `200` (deactivate included), never `204`.
  - A method's return value is JSON-encoded in the body. A reminder answers with an empty body.
  - An unknown actor type, unknown method or unresolvable actor answers `404`.
  - The timer callback runs the method named in `callback` with `data`.
  - A reminder decodes its body with `Reminder::fromApi` and calls `IActor::remind`.
- **Actor config and health.** Behaviour matches today's `ConfigRouteHandler` and `HealthRouteHandler`. An unhealthy
  `HealthCheck` answers `503`.
- **Subscription discovery.** Lists every declared subscription in the B3 shape. That means subscriptions registered
  with a handler and declaration-only subscriptions, whose route is served by the fallback or the framework.
  Optional fields are omitted when unset.
- **Topic delivery.** Decodes the CloudEvent into a `TopicEvent` and calls the topic handler.
  - The handler returns a `DeliveryStatus` (`SUCCESS`, `RETRY`, `DROP`), or `null`/void for `SUCCESS`. The SDK
    answers `200` with `{"status": …}`.
  - If the handler throws, the SDK answers `500`, so Dapr retries.
  - If the body is not a decodable CloudEvent, the SDK answers `200 {"status":"DROP"}` and logs an error. Retrying
    a malformed event cannot succeed.
  - CloudEvent decoding must accept RFC 3339 `time` values with or without fractional seconds and with `Z` or an
    offset. An unparseable `time` leaves `time` null instead of failing.
- **Bulk topic delivery.** The subscription's configuration selects it, not the request body. A subscription with
  `bulkSubscribe.enabled` gets bulk deliveries, and the handler parses its route's bodies as bulk envelopes. Each entry
  goes to the same per-event topic handler. Each entry's outcome becomes its status, and a throwing entry becomes
  `RETRY` without affecting the others. The response always lists every received `entryId`. A bulk entry's `metadata`
  overrides a request header with the same key in `TopicEvent` metadata.
  - A subscription with `rawPayload` metadata gets the payload bytes base64-encoded in each entry's `event` string.
    The handler decodes that string strictly into the data of a synthetic CloudEvent (`id` the entry ID, `source`
    `dapr`, `datacontenttype` the entry's `contentType` or `application/octet-stream`), the same way it decodes the
    `data_base64` of a single raw delivery: `data` is the decoded string, whatever the content type. It never inspects
    the decoded payload, so business JSON containing `specversion` stays a payload. An `event` that is not a valid
    base64 string is `DROP` for that entry; the other entries are unaffected.
  - Dapr reads the exact `rawPayload` key and parses its value as a Go boolean. Any other key or value means
    CloudEvent objects, and an entry that is not a valid CloudEvent object is `DROP`.
- **Input bindings.**
  - `OPTIONS` on a registered binding route answers `200`.
  - `POST` decodes the body (JSON when it parses, else the raw string) into a `BindingEvent` and calls the binding
    handler. The SDK answers `200`. A non-null return value is JSON-encoded as the body. Dapr 1.19 reads that body
    on HTTP but does not execute `state` or `to` from it, so an app that wants to save state or forward to an
    output binding calls those APIs itself.
  - If the handler throws, the SDK answers `500`.
- **Jobs.**
  - `POST /job/{jobName}` calls the handler registered for that name. If none is registered, it calls the catch-all
    job handler.
  - If neither exists, the SDK answers `404` (Dapr logs it and does not retry). If the handler throws, it answers
    `500`. Success answers `200`.
  - The body is never rejected: it is JSON-decoded when it parses, `null` when empty, and otherwise the raw string.
    The sidecar sends any payload that is not a `google.protobuf.Value` as raw bytes, and a `400` would only mark
    the trigger failed for a body that cannot change.
  - Single-segment names only. The sidecar appends the name to `/job/` without escaping it, so only a name that
    arrives as exactly one path segment can be routed. `DaprAppHandler` rejects any other name with
    `InvalidArgumentException` when it is built: an empty name, `.` or `..`, and names containing `/`, `%`, `?`, `#`
    or a control character.

### B5. Framework-neutral registration

Registration is plain PHP objects and closures. There is no container, attribute scanning or framework type.

- `Dapr\AppCallback\AppCallbacks` (the registry):
  - `topic(Subscription $subscription, TopicHandler|Closure|string|null $handler = null)`. A `null` handler declares
    the subscription without routing its delivery.
  - `binding(string $name, InputBindingHandler|Closure|string $handler, ?string $route = null)`. The route defaults
    to `'/' . $name`. A route without a leading slash, as the sidecar tolerates in the component's `route` metadata,
    gets one before any reserved-path or collision check, so `cron` and `/cron` are the same route.
  - `job(string $name, JobHandler|Closure|string $handler)` and `anyJob(JobHandler|Closure|string $handler)`.
- Handler contracts, in `Dapr\AppCallback`:
  - `TopicHandler::handle(TopicEvent $event): ?DeliveryStatus`
  - `InputBindingHandler::handle(BindingEvent $event): mixed`
  - `JobHandler::handle(JobEvent $event): void`
  - A `Closure` with the same parameter and return shape is accepted wherever an interface is.
- A `string` handler is an identifier. It is resolved once, lazily, on first dispatch, through a `HandlerResolver`
  (`resolve(string $id): object`). The default resolver uses the configured `Dapr\Actors\ObjectFactory`
  (ADR 0003). The bridges pass container-backed resolvers, so handlers are ordinary framework services.
- Event value objects, in `Dapr\AppCallback`:
  - `TopicEvent`: pubsub name, topic, the decoded `Dapr\PubSub\CloudEvent`, request metadata (headers), and the
    bulk entry ID when there is one.
  - `BindingEvent`: binding name, decoded data, raw body, content type, metadata from headers.
  - `JobEvent`: job name, decoded data, raw body.
- `Dapr\PubSub\Subscription` gains optional, trailing constructor parameters: `metadata` (`array<string,string>`),
  `deadLetterTopic` (`?string`) and `bulkSubscribe` (`?BulkSubscribe` with `enabled`, `maxMessagesCount`,
  `maxAwaitDurationMs`). `route` becomes optional. When it is omitted it defaults to
  `/dapr/pubsub/{pubsubname}/{topic}`, with each segment `rawurlencode`d. Existing positional calls
  `new Subscription($pubsub, $topic, $route)` keep working.
- `PubSubConfiguration` keeps its role: the default pubsub name plus declaration-only subscriptions that feed the
  registry.

### B6. Plain-PHP host

- `Dapr\AppCallback\DaprAppBuilder` builds a working `DaprAppHandler` without a container. It provides defaults for
  every collaborator:
  - Guzzle's `HttpFactory` as the PSR-17 factory
  - a `NullLogger`
  - `ConstructorObjectFactory`
  - the default middleware stack (`Tracing`, `TokenAuth`, `ActorToken`, `ApplicationJson`)
  - a Dapr HTTP client at `DAPR_HTTP_PORT` (default `3500`) for actor state
- Every default can be replaced: logger, PSR-17 factories, object factory, handler resolver, middleware
  configuration, `HealthCheck`, Dapr client, and fallback handler.
- Actors whose state classes need `ActorHandler` and `LoggerInterface` must work with the builder's defaults. The
  integration fixture's `SimpleActor` is the reference case.
- `SapiEmitter` moves from `examples/` into the library as `Dapr\AppCallback\SapiEmitter`. It is an opt-in host
  utility and has side effects only when the host calls `emit()`. ADR 0001 forbids the core from *requiring* globals,
  which this does not.
- The demonstrable host is `examples/frameworkless/index.php`. Run from the repository root with
  `php -S 127.0.0.1:8080 examples/frameworkless/index.php`, it serves:
  - one actor type
  - one topic subscription with a handler
  - one bulk subscription
  - one input binding
  - one named job
  - a fallback route `GET /` returning `{"status":"ok"}`

  It uses only runtime dependencies plus `autoload.php`. The file stays short enough to read as documentation (target
  under 80 lines, excluding the actor class).

### B7. Symfony bridge

- `DaprBundle` makes a real kernel load `DaprExtension`, or moves the extension logic into the bundle. Either way,
  booting a kernel with `DaprBundle` and a `dapr:` config registers the Dapr services. This fixes (d).
- Config:
  - `actors: [{class, type?}]` builds `ActorConfig` as `type => class`. `type` defaults to the class's short name.
    This fixes (a).
  - `actors_config` durations (`idle_timeout`, `scan_interval`, `drain_timeout`) accept integer seconds or an
    ISO 8601 duration string. They become `DateInterval` services.
  - `actors_config.reentrancy: {enabled: bool, max_stack_depth: ?int}` replaces `reentrant_config` and becomes a
    `ReentrantConfig`. Disabled or absent means `null`. This fixes (b).
  - Invalid values fail when the container is built.
  - `subscriptions: [{pubsub_name, topic, route?, handler?, metadata?, dead_letter_topic?, bulk?: {enabled,
    max_messages_count?, max_await_duration_ms?}}]`. This fixes (c).
  - `bindings: [{name, handler, route?}]` and `jobs: [{name, handler}]`, where name `'*'` registers the catch-all.
  - `handler` is a service ID.
- The container must compile and dump with every option set. Value objects go into definitions as `Definition`s,
  never as live objects.
- Handlers resolve through a service locator built from the referenced service IDs. It is wired as a
  `HandlerResolver`, so handler services can stay private.
- Routing: the bundle provides a route loader of type `dapr`. It turns `DaprAppHandler::routes()` into Symfony routes
  that all target one bridge controller. Apps import it with `$routes->import('.', 'dapr')`.
- The controller converts the HttpFoundation request to PSR-7, calls the handler, and converts the response back.
  The converter lives in `Dapr\Bridge\HttpFoundation` and the Laravel bridge reuses it. It uses only
  `guzzlehttp/psr7` and `symfony/http-foundation`, with no `symfony/psr-http-message-bridge`. It must preserve
  method, path, query, headers, raw body, status, response headers and body.
- `examples/symfony` uses the new config and route import.

### B8. Laravel bridge

- `config/dapr.php` gets the same shape and semantics as B7: `actors`, `actors_config` with durations and
  `reentrancy`, `subscriptions` with `handler`/`dead_letter_topic`/`bulk`, `bindings`, `jobs`. This fixes the
  Laravel equivalents of (a) and (b).
- `handler` is a container-resolvable class or binding name, resolved through the container.
- The provider registers `DaprAppHandler` as a singleton. On boot it registers one route per `CallbackRoute`, all
  targeting an invokable bridge controller that reuses the B7 converter.
- Routes are on by default and switched by `dapr.routes.enabled`. They must not join the `web` middleware group,
  because CSRF would reject the sidecar's POSTs. `dapr.routes.middleware` (default `[]`) lets apps add their own.
- Routes use a controller class, not closures, so `php artisan route:cache` works.

### B9. Retiring `examples/App.php`

- `tests/integration/app.php`, `examples/frameworkless`, `examples/pubsub`, `examples/actor` and `examples/secrets`
  all move to `DaprAppHandler`. Their own non-Dapr routes (`/test/*`, `/do_tests`, `/say_something`, `/method/…`,
  `/list-secrets`, …) move to a small fallback handler in each host. A `match` on method and path is enough; examples
  do not pull in a router.
- Then these are deleted:
  - `examples/App.php`, `examples/InvokerParameterResolver.php`, `examples/SapiEmitter.php`
  - the php-di wiring for `App` in `examples/config.php`, or the whole file if nothing uses it
  - `src/Routes/*` and their registrations in both bridges
  - `tests/AppTest.php` and the `App`-specific cases in `tests/ExampleEnvironmentTest.php`, after their behaviour is
    covered by `DaprAppHandler` tests
- `nikic/fast-route`, `php-di/invoker` and `psr/http-server-middleware` leave `require-dev` once nothing references
  them.

### B10. Dependencies

- Add `psr/http-server-handler: ^1.0` to `require`. It contains one interface, depends only on `psr/http-message`
  (already required), and is the contract hosts mount. Without it the handler could not be a PSR-15 handler, and every
  host would need an adapter.
- Add `psr/http-factory: ^1.1` to `require`. The handler and builder type against `ResponseFactoryInterface` and
  `StreamFactoryInterface`. It is already installed through `guzzlehttp/psr7`, so declaring it adds nothing to an
  install and stops the core relying on a transitive dependency.
- `psr/http-server-middleware` is **not** added. The fallback handler covers composition, and no core class
  implements `MiddlewareInterface`.
- `require-dev` gains the framework packages the bridge tests need: `symfony/routing`, `symfony/http-foundation`,
  `illuminate/routing`, `illuminate/http`, at the majors already used (`^8.1`, `^13.0`). `suggest` names them for the
  bridges.

### B11. API break policy

This is a modernization branch, and breaks in the app-hosting surface are allowed without deprecation shims. Every
break must be listed in a new "Upgrading" section of `readme.md`, with the replacement. Expected breaks:

- removal of `Dapr\Routes\*` and `Dapr\PubSub\Subscriptions`, or its replacement by the registry's serialisation
- removal of `Dapr\Examples\App` and its helpers
- Symfony and Laravel config keys: `reentrant_config` becomes `reentrancy`, the duration semantics change, and
  handler keys are added
- the status code changes listed in B4: deactivate `200`, unhealthy `503`
- route matching (B2): literal route segments now match percent-decoded on both sides, so `/t/a%3Ab` and `/t/a:b` are
  one route, and registering both is a collision (`InvalidArgumentException` when the handler is built). Placeholder
  decoding is unchanged: a placeholder segment is decoded once. Replacement: none needed. An app that registered two
  routes differing only in that spelling must drop one.

Everything else stays source-compatible, including the `Subscription` positional constructor. ADR 0004 records the
app-callback architecture: core-owned PSR-15 handler, built-in routing, registry and resolver, and SapiEmitter in
core.

### B12. Error mapping (all callbacks)

All error bodies are JSON `{"errorCode": "<code>", "message": "<text>"}` with `Content-Type: application/json`. They
contain no file paths, line numbers or traces.

| Condition | Status |
|---|---|
| No route owns the path (no fallback) | `404`, `ERR_NOT_FOUND` |
| Path owned, method not allowed (no fallback) | `405` + `Allow`, `ERR_METHOD_NOT_ALLOWED` |
| `TokenAuth` rejects the request | `401`, `ERR_UNAUTHORIZED` |
| Unknown actor type, unknown actor method, or `Dapr\exceptions\Http\NotFound` | `404`, `ERR_ACTOR_NOT_FOUND` or `ERR_NOT_FOUND` |
| Malformed JSON body on an actor callback | `400`, `ERR_MALFORMED_REQUEST` |
| Undecodable topic delivery | `200 {"status":"DROP"}`, logged at error level |
| Topic, binding, job or actor handler throws | `500`, `ERR_CALLBACK_FAILED`, message = exception message, logged at error level with the exception |
| No job handler for the name | `404`, `ERR_JOB_HANDLER_NOT_FOUND` |
| Unhealthy `HealthCheck` | `503` |

The response middleware (`ApplicationJson`, `ActorToken`) and trace-header propagation run on every response,
including error responses. An exception in request middleware is mapped by the same table.

## Exclusions

- Pub/sub v2 routing rules (`routes.rules` with CEL `match`). Declarations use the single-`route` shape. A later
  work item can add rules.
- A dedicated bulk handler contract. Bulk entries are dispatched one by one to the per-event handler.
- Streaming subscriptions (client-initiated gRPC) and any gRPC app channel.
- Workflows. The workflow runtime is an outbound gRPC work-item stream with no HTTP app callback. Running it as a
  long-lived Symfony command or Laravel artisan worker is separate work.
- Actor `entitiesConfig`, the `X-DaprRemindercancel` reminder-cancel header (in source only, undocumented), and the
  1.19 `Dapr-Actor-Activation-Id` header.
- Using the `X-DaprErrorResponseHeader` actor error signal. Exceptions answer `500`, which callers already handle.
- Attribute-based handler discovery (for example `#[AsTopicHandler]`).
- A PSR-15 `MiddlewareInterface` variant of the handler.
- A Laravel example app. The bridge is proven by unit tests.
- Changes to `DaprClient` or the outbound handlers, except where actor reentrancy forwarding needs a fix.

## Constraints

- Core code under `src/` outside `src/Bridge` must not reference any container, router or framework package (ADR
  0001, ADR 0003). It must work without globals; only `SapiEmitter::emit()` touches the SAPI, and only when called.
- The handler must be reusable across requests in long-running workers (FrankenPHP worker mode, RoadRunner, Swoole).
  Per-request state must not leak between requests. The reentrancy token is reset on every request, including after
  an exception. The routing table is built once.
- PHP `^8.5`, the project's code style (`AGENTS.md`), and Mago (`composer lint`, `composer analyze`) clean, or with
  justified `@mago-expect` matching the existing style.
- Unit tests cannot reach a sidecar. Every behaviour in B2–B8 and B12 must be provable by unit tests: PSR-7 requests
  in, PSR-7 responses out, with Guzzle `MockHandler` for any outbound call. Only the end-to-end behaviour listed below
  waits for CI.
- Xdebug and `ext-grpc` are unavailable locally. Do not make unit tests depend on them.

## Completion criteria

1. `composer.json` `require` lists `psr/http-server-handler` and `psr/http-factory`, and nothing else is added there.
   `composer validate` passes. `nikic/fast-route`, `php-di/invoker` and `psr/http-server-middleware` are gone from
   `composer.json`.
2. `grep -rE 'Dapr\\Examples\\App|Dapr\\Routes\\|FastRoute|Invoker\\' src tests examples` finds nothing, excluding
   vendored example dependencies.
3. Unit tests prove every row of B3 and B12 for `DaprAppHandler`: routing (B2), each actor callback, config, health,
   discovery, single and bulk delivery, binding probe and event, named and catch-all jobs, error mapping, auth, tracing
   headers, reentrancy forwarding to an outbound actor call, the fallback, and reuse across two consecutive requests.
4. Running `php -S 127.0.0.1:<port> examples/frameworkless/index.php` without a sidecar answers:
   - `GET /dapr/config` → 200 with the actor entity
   - `GET /dapr/subscribe` → 200 with both subscriptions
   - `GET /healthz` → 200
   - `OPTIONS /<binding>` → 200
   - a CloudEvent `POST` to the topic route → `{"status":"SUCCESS"}`
   - a bulk `POST` → statuses for every entry
   - `POST /job/<name>` → 200
   - `GET /` → `{"status":"ok"}`
   - an unknown path → 404 JSON

   An automated unit-suite test starts the built-in server and asserts these. It must skip, not fail, when it cannot
   bind a port.
5. A test boots a Symfony kernel with `DaprBundle`. With `type`, durations, `reentrancy`, subscriptions with
   handlers, bindings and jobs configured, the container compiles and dumps. `ActorConfig` has the configured types,
   `DateInterval`s and `ReentrantConfig`. The `dapr` route loader yields exactly the handler's routes. A request
   through the bridge controller reaches a handler service.
6. A test registers `DaprServiceProvider` in an Illuminate container with a router. With the same options it
   resolves `ActorConfig` correctly, registers the handler's routes outside the `web` group (or not at all when
   disabled), and a request dispatched through the router reaches a handler.
7. The HttpFoundation↔PSR-7 converter has round-trip tests for method, path with encoded characters, query,
   multi-value headers, raw body and status.
8. `vendor/bin/phpunit -c phpunit.xml --no-coverage` passes. It had 327 tests at 347fff3; tests may be removed only
   with `App`. `composer lint` and `composer analyze` report no new findings.
9. `tests/integration/app.php` uses `DaprAppHandler`. The integration suite asserts these against Dapr 1.19, through
   `/do_tests` and the phpunit integration tests:
   - an actor reminder and timer actually fired
   - a single and a bulk pub/sub delivery reached their handlers
   - the cron input binding reached its handler
   - a job scheduled through `JobsHandler` called back with its data
10. `readme.md` documents plain-PHP, Symfony and Laravel hosting and the Upgrading section (B11). `AGENTS.md`
    "Architecture"/"Common Patterns" no longer describe `App`/php-di as the core. `adr/0004-…` exists.

## Verification split

- **Unit suite (local and CI `php.yml`).** Criteria 1–8 and 10. Each ticket names its own tests. Contract fidelity is
  checked against fixture payloads copied from the B3 shapes, such as a Dapr-style CloudEvent with `traceparent` and
  `data_base64`, a bulk envelope, a timer body and a job body.
- **CI only (`.github/workflows/integration.yml` and the `integration-tests`/`examples` jobs in `php.yml`, Docker
  with Dapr 1.19).** Criterion 9, plus the actor and secrets example images. These alone prove four things:
  - the sidecar accepts the generated `/dapr/config` and `/dapr/subscribe`
  - the real delivery shapes, including bulk and raw payload, decode
  - reminder, timer and job callbacks arrive at the paths in B3
  - the binding `OPTIONS` probe subscribes

  `integration.yml` only runs on pushes and PRs targeting `main`. The coordinator must get a run, for example on a
  PR against `main`, before this work is called done.

## Decisions and rationale

- **Core-owned handler, not a framework adapter per host.** The Dapr contract is one protocol. Implementing it once
  in core and making the bridges thin forwarders gives plain PHP, Symfony and Laravel identical behaviour and one set
  of contract tests.
- **Built-in matcher instead of a router dependency.** The route set is small and fixed: four fixed shapes plus
  registered literal paths. A segment matcher is a few dozen lines. A router package would bring back exactly the
  dependency 347fff3 removed.
- **`CallbackRoute` table exposed.** The bridges need compile-time route lists (Symfony route cache,
  `artisan route:cache`). Exposing the handler's own table keeps one source of truth.
- **Fallback handler instead of middleware.** It avoids `psr/http-server-middleware` and gives plain PHP a natural
  place for its own routes.
- **Registry with interfaces and closures, lazily resolved string IDs.** Closures suit plain PHP. String IDs plus a
  `HandlerResolver` let frameworks keep handlers as lazy services. The default resolver reuses ADR 0003's
  `ObjectFactory`, so no new container abstraction is needed.
- **Handler exceptions on topics answer 500, not `RETRY`.** Both cause redelivery. A 500 also shows up in sidecar
  logs and metrics as a failure.
- **Undecodable deliveries answer `DROP`.** Redelivery cannot fix them, and retrying forever blocks the
  subscription.
- **Own HttpFoundation converter.** Dapr callbacks are small JSON requests with no files or cookies.
  `symfony/psr-http-message-bridge` would be a third optional dependency for both bridges.

## Decisions (2026-11-11)

1. In the bridges, the actor `type` defaults to the class short name when it is omitted.
2. The default subscription route is `/dapr/pubsub/{pubsub}/{topic}` when none is given.
3. A workflow-worker host for Symfony and Laravel (console command) is a later, separate work item. It stays out of
   scope here.
4. The Upgrading section names no target version.

## Sources

- Dapr docs v1.19 (docs.dapr.io, version selector "v1.19 (latest)"), read 2026-11-11. These four pages were read:
  - Actors API, app callbacks and reentrancy header:
    <https://docs.dapr.io/reference/api/actors_api/>
  - Pub/sub API, discovery and status semantics: <https://docs.dapr.io/reference/api/pubsub_api/>
  - Bindings API, input binding probe and response: <https://docs.dapr.io/reference/api/bindings_api/>
  - Jobs API: <https://docs.dapr.io/reference/api/jobs_api/>. It documents only the scheduler-side API; the callback
    contract comes from source.
  - The rest of the contract is verified from source only: bulk envelope, raw-payload wrapping, health-probe status,
    `dapr-api-token` on app calls, and job callback.
- `dapr/dapr` source, `release-1.19` @ `3bd83f5` (cross-checked against `release-1.16` @ `6a474a4`):
  - `pkg/actors/targets/app/transport/http/http.go`: invoke needs exactly 200, 404 is permanent,
    `X-DaprErrorResponseHeader`, deactivate needs 200
  - `pkg/actors/api/api.go`: `ReminderResponse` and `TimerResponse` JSON
  - `pkg/actors/targets/app/lock/lock.go`: `Dapr-Reentrancy-Id`
  - `pkg/config/app_configuration.go`: `/dapr/config` fields. `actorScanInterval` is not read by 1.19, so it stays
    harmless. `remindersStoragePartitions` is deprecated.
  - `pkg/channel/http/http_channel.go`: `HealthProbe`, `GetAppConfig`, `constructJobRequest` (`/job/{name}`, body
    rules), `dapr-api-token`
  - `pkg/runtime/pubsub/subscriptions.go`: `SubscriptionJSON` and discovery status handling
  - `pkg/runtime/subscription/subscription.go`: raw payload wrapped in a CloudEvent
  - `pkg/runtime/subscription/bulksubscription.go`: raw bulk entries are `base64.StdEncoding.EncodeToString` of the
    payload, `contentType` defaults to `application/octet-stream`; non-raw entries are unmarshalled CloudEvents
  - `pkg/runtime/pubsub/bulksubscribe_events.go`: `event` is `any`, serialised as the entry's JSON value
  - `dapr/components-contrib` `metadata/utils.go` (`IsRawPayload`: exact `rawPayload` key, `strconv.ParseBool`) and
    `pubsub/envelope.go` (`FromRawPayload`: single raw delivery is always `data_base64`,
    `datacontenttype: application/octet-stream`)
  - `pkg/runtime/subscription/postman/http/http.go`: single and bulk delivery and status interpretation
  - `pkg/runtime/pubsub/bulksubscribe_events.go`: bulk envelope and entry fields
  - `pkg/runtime/processor/binding/send.go`: `OPTIONS` probe (2xx or 405) and delivery
- Readiness and jobs behaviour, from `dapr/dapr` `release-1.19` source (read for ticket 04's integration readiness
  probe):
  - `GET /v1.0/healthz` answers `204` only when every health target is ready. With actors enabled that includes
    `internal-placement-service`, ready after the first dissemination (`pkg/actors/internal/placement/loops/…`), and
    `scheduler-watch-hosts` (`pkg/runtime/scheduler/internal/watchhosts/watchhosts.go`). The integration readiness
    probe, which calls `/v1.0/healthz`, therefore gates on placement and scheduler.
  - The Jobs API blocks for up to 30 seconds waiting for scheduler clients (`pkg/api/universal/jobs.go`).
- Repository state at 347fff3: `examples/App.php`, `src/Routes/*`, `src/Bridge/Symfony/**`, `src/Bridge/Laravel/**`,
  `vendor/symfony/dependency-injection/Kernel/AbstractBundle.php` (defect d), `adr/0001`–`0003`.
