---
status: todo
depends_on: [027/02]
---

# 027/03 — Make reentrancy a handler-owned scope and delete `ActorToken`

Spec: [027 Middleware & Reentrancy Pipeline](../spec.md) (Finding **F3**).

## Outcome

Give `DaprAppHandler::handle()` single ownership of the per-fiber reentrancy token scope via `ReentrancyTokenContext::within()`, restoring the previous token on exit/unwind and echoing `Dapr-Reentrancy-Id` from the accepted request rather than ambient context.

## Completion Boundary

- Add `within(array $id, \Closure $work): mixed` to `src/Client/ReentrancyTokenContext.php` and delete `setToken()` / `clearToken()`.
- Run `within()` inside `DaprAppHandler::handle()` only after request middleware passes, and echo `Dapr-Reentrancy-Id` directly from the accepted request.
- Delete `src/Middleware/Defaults/ActorToken.php`, remove it from `HttpMiddlewareConfiguration::defaults()`, and delete `SharedTokenContext::assertMiddlewareShares()`.
- Update `tests/ActorTokenTest.php`, `tests/HttpMiddlewareConfigurationTest.php`, and `tests/DaprAppHandlerTest.php` (`:523`, `:669`, `:681`, keeping `027/01` tests green).

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/DaprAppHandlerTest.php tests/ActorTokenTest.php tests/HttpMiddlewareConfigurationTest.php tests/HostedActorIdentityTest.php && composer analyze && composer lint
```
