---
status: agreed
priority: 7
depends_on: []
---

# Middleware & Reentrancy Pipeline Redesign (Audit Tier 3-1)

**Source:** Opus `architect` Design assessment at revision `77ee369` (`2.0.0 (unreleased)`).

- [027/01 Pin and fix the 401 Dapr-Reentrancy-Id leak](tickets/01-fix-401-reentrancy-leak.md)
- [027/02 Move default middleware stack into DaprAppHandler and remove bridge middleware wiring](tickets/02-move-default-middleware-into-handler.md)
- [027/03 Make reentrancy a handler-owned scope and delete ActorToken](tickets/03-handler-owned-reentrancy-scope.md)
- [027/04 Move trace header echo into DaprAppHandler and delete Tracing](tickets/04-handler-owned-trace-echo.md)
- [027/05 Replace TokenAuth with AppApiToken and answer 401 directly](tickets/05-app-api-token.md)
- [027/06 Stop rewriting Content-Type via ApplicationJson](tickets/06-remove-application-json-middleware.md)
- [027/07 Delete Middleware pipeline API and update UPGRADE-2.0.md](tickets/07-delete-middleware-pipeline-api.md)
- [027/08 Inline remaining SharedTokenContext check into DaprAppBuilder](tickets/08-inline-shared-token-context.md)

## Agreed Design

**Chosen design (Design C — Handler-owned protocol steps):** `DaprAppHandler::handle()` owns the fixed Dapr protocol steps directly: check `AppApiToken::accepts($request)` → enter `ReentrancyTokenContext::within($id, ...)` → dispatch → decorate response (echo `traceparent`/`tracestate` and, only when accepted, the request's own `Dapr-Reentrancy-Id`). The configurable two-interface pipeline (`src/Middleware/*`, `RequestMiddleware`, `ResponseMiddleware`, `HttpMiddlewareConfiguration`, `Defaults/*`), `DaprAppBuilder::middleware()`, `$middleware` constructor parameter, `ReentrancyTokenContext::{setToken,clearToken}()`, and `SharedTokenContext` are deleted. Users adding custom middleware wrap `DaprAppHandler` (already a PSR-15 `RequestHandlerInterface`) or use framework middleware (`dapr.routes.middleware` / Symfony kernel listeners).

**Alternatives rejected:**
- *Design A (smallest change):* Clearing context at entry and dropping no-op `Tracing::response()` still leaves ordering bugs (e.g., `[ActorToken, TokenAuth]` leaks on `401`) and 4-site bridge wiring duplication.
- *Design B (PSR-15 pipeline):* Adds `psr/http-server-middleware`, keeps caller ordering obligations and `SharedTokenContext` identity checks, and duplicates wrapping `DaprAppHandler` directly.

**Verified findings:**
- **F1:** `RequestMiddleware` returns `RequestInterface`, forcing `asServerRequest()` rechecks and unwritten cross-list ordering.
- **F2:** `Tracing::response()` is dead code; echoing lives in `DaprAppHandler::propagateTraceHeaders()`.
- **F3:** Ambient `ReentrancyTokenContext` forces `SharedTokenContext::assertMiddlewareShares()` scanning.
- **F4 (Live leak, reproduced):** A stale token in context + unauthenticated request returns `401` with `Dapr-Reentrancy-Id: stale-from-elsewhere`; `[ActorToken, TokenAuth]` returns `401` echoing the caller's own ID.

**Compatibility requirements (`2.0.0` unreleased):**
1. Removes public `Dapr\Middleware\*`, `DaprAppBuilder::middleware()`, `DaprAppHandler`'s `$middleware` parameter, `ReentrancyTokenContext::{setToken,clearToken}()`, `Tracing::TRACE_*_KEY`, and (if unused) `Exceptions\Http\Unauthorized`. Updates `UPGRADE-2.0.md` §9 and `CHANGELOG.md`.
2. Fallback and empty Dapr responses no longer receive a default `Content-Type: application/json` (isolated in `027/06`).
3. `401` never echoes `Dapr-Reentrancy-Id`; trace echo is always on; bridges no longer swap `TokenAuth` via container.
