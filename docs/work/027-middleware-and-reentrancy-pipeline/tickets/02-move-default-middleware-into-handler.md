---
status: todo
depends_on: [027/01]
---

# 027/02 — Move default middleware stack into `DaprAppHandler` and remove bridge middleware wiring

Spec: [027 Middleware & Reentrancy Pipeline](../spec.md).

## Outcome

Have `DaprAppHandler` build its own default middleware stack when `$middleware` is omitted, and remove duplicated middleware wiring from Symfony, Laravel, and `examples/config.php`.

## Completion Boundary

- Make `$middleware` temporarily optional (`?HttpMiddlewareConfiguration $middleware = null`, removed in `027/07`) on `DaprAppHandler::__construct()` while keeping `ReentrancyTokenContext` wired.
- Remove middleware service definitions from `src/Bridge/Symfony/Resources/config/services.php`, `src/Bridge/Laravel/DaprServiceProvider.php` (`registerMiddleware()`), `examples/config.php`, and `DaprAppBuilder` default wiring where redundant.
- Delete `testDefaultMiddlewareHonorsContainerBindings` in `tests/LaravelProviderTest.php`.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/DaprAppHandlerTest.php tests/SymfonyBundleTest.php tests/SymfonyBridgeTest.php tests/LaravelProviderTest.php && composer analyze && composer lint
```
