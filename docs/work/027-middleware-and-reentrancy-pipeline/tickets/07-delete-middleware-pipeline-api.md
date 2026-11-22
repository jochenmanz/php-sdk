---
status: todo
depends_on: [027/03, 027/04, 027/05, 027/06]
---

# 027/07 — Delete `Middleware` pipeline API and update `UPGRADE-2.0.md`

Spec: [027 Middleware & Reentrancy Pipeline](../spec.md) (Finding **F1**).

## Outcome

Remove the now-empty `src/Middleware/` namespace (`RequestMiddleware`, `ResponseMiddleware`, `HttpMiddlewareConfiguration`), `$middleware` from `DaprAppHandler` / `DaprAppBuilder`, and `asServerRequest()`, updating `UPGRADE-2.0.md` §9.

## Completion Boundary

- Delete `src/Middleware/RequestMiddleware.php`, `src/Middleware/ResponseMiddleware.php`, `src/Middleware/HttpMiddlewareConfiguration.php` (and empty `src/Middleware/`).
- Remove `$middleware` parameter and `asServerRequest()` from `src/AppCallback/DaprAppHandler.php`, and remove `middleware()` from `src/AppCallback/DaprAppBuilder.php`.
- Update `tests/TypedConfigurationTest.php`, `tests/HttpMiddlewareConfigurationTest.php` (delete), `tests/HostedActorIdentityTest.php`, `tests/DaprAppHandlerTest.php` (`:469`), and `UPGRADE-2.0.md` §9.

## Verification

```bash
composer analyze && composer lint && composer test
```
