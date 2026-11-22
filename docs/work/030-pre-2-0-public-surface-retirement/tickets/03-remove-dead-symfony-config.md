---
status: todo
depends_on: []
---

# 030/03 — Remove dead Symfony config keys and container parameters

Spec: [030 Pre-2.0 Public Surface Retirement & Alignment](../spec.md) (Decision **D2**).

## Outcome

Remove unread Symfony bundle config keys (`grpc_port`, `log_level`, `pubsub.default`, `state.default_store`), unused container parameters (`dapr.grpc_port`, `dapr.log_level`), and the `PubSubConfiguration` service registration.

## Completion Boundary

- Remove `grpc_port`, `log_level`, `pubsub.default`, and `state.default_store` from `src/Bridge/Symfony/DependencyInjection/Configuration.php` and `DaprExtension.php` (plus `dapr.grpc_port` and `dapr.log_level` parameters).
- Remove `PubSubConfiguration` registration from `src/Bridge/Symfony/Resources/config/services.php`.
- Remove misleading `log_level => 'debug'` from `examples/symfony/config/packages/dapr.php` and update `tests/SymfonyBundleTest.php`.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/SymfonyBundleTest.php tests/SymfonyBridgeTest.php tests/SymfonyFrameworkBundleTest.php && composer analyze && composer lint
```
