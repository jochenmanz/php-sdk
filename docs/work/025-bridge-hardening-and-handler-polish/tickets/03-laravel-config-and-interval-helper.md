---
status: todo
depends_on: []
---

# 025/03 — Consolidate Laravel config reading and share `IntervalHelper` duration parser

Spec: [025 Bridge Hardening, Config Unification & Handler Polish](../spec.md) (Criterion **C2**).

## Outcome

Unify Laravel's fragmented config validation (eliminating `TypeError` vs `InvalidArgumentException` drift, silent `client.*` swallowing, and duplicate `dapr.subscriptions` parsing) and share ISO-8601/seconds duration-without-months/years parsing between core, Symfony, and Laravel via `IntervalHelper`.

## Completion Boundary

- Move the shared duration parser (positive seconds or ISO-8601 without months/years) into `src/Helpers/IntervalHelper.php` and reuse it from `src/Bridge/Symfony/DependencyInjection/Configuration.php` and `src/Bridge/Laravel/ActorSettingsReader.php`.
- In `src/Bridge/Laravel/DaprServiceProvider.php` and `ActorSettingsReader.php`:
  - Move `drain_enabled`, `reminders_storage_partitions`, and `cache_class` reads into `ActorSettingsReader` and delete `DaprServiceProvider::{nullableBoolConfig,nullableIntConfig}` (keep `stringConfig()` temporarily because the retained `PubSubConfiguration` binding at line 299 still reads `dapr.pubsub.default`; `030/04` owns removing both the binding and `stringConfig()`).
  - Validate `client.*` settings consistently (accepting numeric strings from `env()`, raising `InvalidArgumentException` with dotted key paths on invalid types).
- Add regression tests in `tests/LaravelProviderTest.php` for invalid `client.*` and `actors_config.*` values.

## Contracts to Preserve

- `InvalidArgumentException` messages naming dotted config keys in `LaravelProviderTest` and `InvalidConfigurationException` in `SymfonyBundleTest`.
- Laravel numeric-string `env()` acceptance and Symfony compile-time `%env()%` rejection for durations.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/LaravelProviderTest.php tests/LaravelRoutesTest.php tests/LaravelFoundationTest.php tests/SymfonyBundleTest.php && composer analyze && composer lint
```
