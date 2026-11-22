---
status: todo
depends_on: [030/03, 030/04]
---

# 030/05 — Delete `PubSubConfiguration` and `DaprAppBuilder::pubSubConfiguration()`

Spec: [030 Pre-2.0 Public Surface Retirement & Alignment](../spec.md) (Decision **D2**).

## Outcome

Delete `src/PubSub/PubSubConfiguration.php` and `DaprAppBuilder::pubSubConfiguration()`, consolidating declaration-only subscriptions on `DaprAppBuilder::topic($subscription)` (default `$handler = null`: discovery lists the subscription while the app or framework serves its route).

## Completion Boundary

- Delete `src/PubSub/PubSubConfiguration.php`.
- Remove `pubSubConfiguration()` from `src/AppCallback/DaprAppBuilder.php`, remove `pubSubConfiguration()` from the `callbacks()` ordering diagnostic (`DaprAppBuilder.php:205,214`), and remove any wiring in `examples/config.php`.
- Update `tests/PubSubCallbackTest.php` (migrating declaration-only subscription tests to `topic($subscription)` and verifying both `/dapr/subscribe` discovery output and app/fallback route delivery) and `tests/TypedConfigurationTest.php`.
- Run a reference check across `src/`, `tests/`, `examples/`, and active guides in `docs/` (excluding `docs/work/` records) confirming zero remaining references to `PubSubConfiguration` or `pubSubConfiguration`.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/PubSubCallbackTest.php tests/TypedConfigurationTest.php && composer analyze && composer lint
```
