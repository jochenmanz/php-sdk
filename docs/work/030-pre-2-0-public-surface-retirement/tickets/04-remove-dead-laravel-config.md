---
status: todo
depends_on: [025/03]
---

# 030/04 — Remove dead Laravel config keys and `PubSubConfiguration` binding

Spec: [030 Pre-2.0 Public Surface Retirement & Alignment](../spec.md) (Decision **D2**).

## Outcome

Remove unread Laravel config keys (`grpc_port`, `log_level`, `pubsub.default`, `state.default_store`, and their `DAPR_*` env reads), the duplicate `PubSubConfiguration` container binding, and the now-unused `DaprServiceProvider::stringConfig()` helper retained by `025/03`.

## Completion Boundary

- Remove `grpc_port`, `log_level`, `pubsub.default`, and `state.default_store` from `src/Bridge/Laravel/Resources/config/dapr.php`.
- Remove the `PubSubConfiguration` binding and `stringConfig()` from `src/Bridge/Laravel/DaprServiceProvider.php` and update `tests/LaravelProviderTest.php`.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/LaravelProviderTest.php tests/LaravelRoutesTest.php tests/LaravelFoundationTest.php && composer analyze && composer lint
```
