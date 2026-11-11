# 01 Handler core, routing and actor callbacks

Spec: [B1](../spec.md#b1-one-psr-15-entry-point), [B2](../spec.md#b2-routing-without-a-router-dependency),
the actor, config and health rows of [B3](../spec.md#b3-dapr-app-callback-contract-dapr-119) and
[B4](../spec.md#b4-what-the-handler-does-for-each-callback), the registry skeleton of
[B5](../spec.md#b5-framework-neutral-registration), the builder and emitter parts of
[B6](../spec.md#b6-plain-php-host), [B10](../spec.md#b10-dependencies) (require only), and
[B12](../spec.md#b12-error-mapping-all-callbacks).

Depends on: nothing.

## Outcome

A plain-PHP caller can build a `DaprAppHandler` with `DaprAppBuilder`, with no container. The handler serves the
following, and reports its routes through `routes()`:

- `GET /dapr/config` and `GET /healthz`
- actor invoke, timer, reminder and deactivate
- a fallback for everything else

The new code sits alongside `src/Routes` and `examples/App.php`. Ticket 05 removes those. `/dapr/subscribe` is not
served yet; ticket 02 adds it.

## Contracts later tickets rely on

- `Dapr\AppCallback\DaprAppHandler implements Psr\Http\Server\RequestHandlerInterface`, with
  `routes(): list<CallbackRoute>`.
- `Dapr\AppCallback\CallbackRoute`: readonly `list<string> $methods` and `string $path` in `{name}` segment syntax.
- `Dapr\AppCallback\AppCallbacks` (the registry) and `Dapr\AppCallback\HandlerResolver` (`resolve(string $id): object`)
  with a default backed by `Dapr\Actors\ObjectFactory`. It only needs to exist and resolve lazily here. Topic, binding
  and job registration arrive in tickets 02–03. Leave the internal extension points to the author.
- `Dapr\AppCallback\DaprAppBuilder` with the overridable defaults listed in B6, and `build(): DaprAppHandler`.
- `Dapr\AppCallback\SapiEmitter`: same behaviour as `examples/SapiEmitter.php`, copied into the library. The example
  copy is deleted in ticket 05.
- The error body and code names from B12.

## Acceptance

- `composer.json` `require` gains `psr/http-server-handler ^1.0` and `psr/http-factory ^1.1`. `composer validate`
  passes.
- Routing behaves as B2:
  - literal routes win over templates
  - percent-decoding happens once
  - no trailing-slash match
  - a method mismatch goes to the fallback, or answers `405` with `Allow` when there is none
  - an unmatched path goes to the fallback, or answers `404` JSON
  - duplicate or reserved-path registration throws `InvalidArgumentException` at build
- Actor callbacks behave as B4:
  - exactly `200` on success, deactivate included
  - JSON return value for methods
  - empty body for reminders
  - the timer runs `callback` with `data`
  - unknown type or method answers `404`
  - a throwing actor method answers `500` with the B12 body, and state is rolled back as today
- Reentrancy: a `Dapr-Reentrancy-Id` on an incoming actor call is sent on an outbound `ActorHandler` call made inside
  that actor method. The next request without the header sends none. Check the second part after a request that threw,
  too.
- The `TokenAuth` failure (`401`), tracing-header propagation and response middleware apply to all responses,
  including errors and fallback responses.
- One handler instance serves two consecutive requests correctly, which shows no per-request state leaks.
- The builder hosts an actor whose state class needs `ActorHandler` and `LoggerInterface` with no extra wiring.
- ADR `adr/0004-app-callback-handler.md` records the decisions in the spec's "Decisions and rationale". Status:
  Accepted.

## Verification

- New unit tests drive `DaprAppHandler::handle()` with Guzzle `ServerRequest`s and assert status, headers and the
  JSON body. Outbound sidecar calls use Guzzle `MockHandler`, following the `DaprTests` helpers.
- Use B3-shaped fixture bodies: a timer body with `callback`/`data`/`dueTime`/`period`, and a reminder body.
- `vendor/bin/phpunit -c phpunit.xml --no-coverage` passes. The existing 327 tests are untouched.
- `composer lint` and `composer analyze` report no new findings.
- CI-only: the real sidecar accepting these responses is proven in ticket 04.

## Done when

The tests above are committed and green. Nothing under `src/` outside `src/Bridge` references a container, router or
framework package. `src/Routes` and `examples/App.php` still exist and still pass their tests.
