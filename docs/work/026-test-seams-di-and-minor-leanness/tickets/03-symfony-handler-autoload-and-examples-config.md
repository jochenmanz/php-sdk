---
status: todo
depends_on: []
---

# 026/03 — Auto-load handlers in Symfony `services.php` and clean up `examples/config.php`

Spec: [026 Test Seam Decoupling, DI Wiring & Minor Leanness](../spec.md) (Criterion **C3**).

## Outcome

Replace the 17 manual handler `set()` registrations in Symfony `services.php` with a single scoped `$services->load('Dapr\\Client\\Handlers\\', ...)` rule (keeping the single `ActorHandler` override), and clean up stale/missing handler entries in `examples/config.php`.

## Completion Boundary

- In `src/Bridge/Symfony/Resources/config/services.php`: replace lines 61–77's manual `set()` list with `$services->load('Dapr\\Client\\Handlers\\', ...)` matching `*Handler.php` plus the single `ActorHandler` `$reentrancyTokenContext` override.
- In `examples/config.php`: remove obsolete manual `constructorParameter` overrides for `jobs`/`crypto`/`conversation` and ensure `BinaryStoreHandler`, `SearchHandler`, and `VectorHandler` are registered consistently.

## Contracts to Preserve

- Every `Dapr\Client\Handlers\*` class remains injectable as a singleton in Symfony; overriding `SidecarTransport`, `ActorHandler`, `HealthCheck`, or `TokenAuth` continues to take effect.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/SymfonyBundleTest.php tests/SymfonyActorWiringTest.php tests/SymfonyFrameworkBundleTest.php && composer analyze && composer lint
```
