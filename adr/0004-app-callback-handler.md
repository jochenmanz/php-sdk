# ADR 0004: Core-Owned App Callback Handler

- Status: Accepted
- Date: 2026-11-11
- Deciders: SDK maintainers
- Related: adr/0001-library-first-core-and-bootstrap-boundary.md, adr/0003-sdk-owned-object-factory-for-actors.md,
  docs/work/001-app-callback-handler/spec.md

## Context

The outbound side of the SDK (`DaprClient`) is complete enough for plain PHP, Symfony and Laravel. The inbound side is
not. The code that answers the sidecar's calls to the app (URL matching, dispatch, error mapping, response
serialisation) lives in `examples/App.php`. It depends on `nikic/fast-route`, `php-di/invoker` and
`psr/http-server-middleware`, which are `require-dev` only since 347fff3. A library user cannot use it. Nothing in the
library receives pub/sub deliveries, input binding events or job triggers. The Symfony and Laravel bridges register
services but no routes.

## Decision

The core owns the whole sidecar-to-app contract and exposes it as one PSR-15 request handler,
`Dapr\AppCallback\DaprAppHandler`. The bridges become thin forwarders.

- **Core-owned handler, not a framework adapter per host.** The Dapr contract is one protocol. Implementing it once in
  core gives plain PHP, Symfony and Laravel identical behaviour and one set of contract tests.
- **Built-in matcher instead of a router dependency.** The route set is small and fixed: a few fixed shapes plus
  registered literal paths. A segment matcher is a few dozen lines. A router package would bring back exactly the
  dependency 347fff3 removed. Matching is exact: percent-decoding happens once, there is no trailing-slash
  normalisation, and literal routes win over templated ones.
- **`CallbackRoute` table exposed through `routes()`.** The bridges need compile-time route lists (Symfony route
  cache, `artisan route:cache`). Exposing the handler's own table keeps one source of truth. Placeholders use the
  `{name}` syntax that Symfony and Laravel read.
- **Fallback handler instead of middleware.** Requests the handler does not own go to an optional
  `RequestHandlerInterface`. This avoids `psr/http-server-middleware` and gives a plain-PHP app a natural place for its
  own routes.
- **Registry with interfaces and closures, lazily resolved string IDs.** Closures suit plain PHP. String identifiers
  plus a `HandlerResolver` let frameworks keep handlers as lazy services. The default resolver reuses ADR 0003's
  `ObjectFactory`, so no new container abstraction is needed.
- **Handler exceptions on topics answer 500, not `RETRY`.** Both cause redelivery. A 500 also shows up in sidecar
  logs and metrics as a failure.
- **Undecodable deliveries answer `DROP`.** Redelivery cannot fix them, and retrying forever blocks the subscription.
- **Own HttpFoundation converter in the Symfony bridge.** Dapr callbacks are small JSON requests with no files or
  cookies. `symfony/psr-http-message-bridge` would be a third optional dependency for both bridges.
- **`SapiEmitter` lives in core.** It is an opt-in host utility and touches the SAPI only when `emit()` is called, so
  ADR 0001's rule that the core must not *require* globals still holds.
- **Per-request state does not leak.** The handler is reusable in long-running workers. The routing table is built
  once, and the actor reentrancy token is cleared after every request, including after a failure.
- **Dependencies.** `require` gains `psr/http-server-handler` (the interface hosts mount) and `psr/http-factory` (the
  PSR-17 interfaces the handler types against, already installed through `guzzlehttp/psr7`). Both are PSR interface
  packages.

Dapr callbacks answer errors with a JSON body `{"errorCode", "message"}` and no file paths or traces. The status and
code per condition are listed in the spec (B12).

## Consequences

- No file under `src/` outside `src/Bridge` references a container, router or framework package.
- `examples/App.php`, `src/Routes/*` and their registrations are removed in a later step of the work item. This breaks
  the app-hosting surface without deprecation shims, as allowed on this modernisation branch. The breaks are listed in
  the readme's Upgrading section.
- Actor callbacks answer exactly `200` on success (deactivate included), unhealthy answers `503`, and an unknown actor
  type or method answers `404`. The old handlers answered `204` and `500`.
- Workflows are not part of the handler. The workflow runtime is an outbound gRPC work-item stream with no HTTP app
  callback.
