# Handoff: Infection Mutation Testing

## Goal

Use Infection mutation testing to identify test gaps and improve test quality across the Dapr PHP SDK.

## Current State

Infection 0.29.14 installed and configured. First full run completed on `feat/php-version-bump` branch.

### Setup

- Config: `infection.json5`
- Logs: `infection.log` (escaped + skipped mutants), `infection-summary.log`
- Run command: `./vendor/bin/infection --show-mutations --no-progress 2>/dev/null`
- `google/protobuf` and `grpc/grpc` added to `composer.json` `require` (were only in `suggest`). `GPBMetadata\\` PSR-4 autoload mapping added.

## Results

```
Total mutations:  4426
Killed:            468 (10.6%)
Escaped:           195 (4.4%)
Not Covered:      3412 (77.1%)
Errored:           250 (5.6%)
Skipped:           101 (2.3%)
```

77% Not Covered is almost entirely Workflow/Runtime protobuf generated classes with zero tests.

## Escaped Mutants by File (non-Workflow)

| Escaped | File | Key Mutations |
|---------|------|---------------|
| 32 | `src/Actors/Internal/Caches/FileCache.php` | Path concatenation (`.` removed/reordered), `unserialize()` security flag (`allowed_classes`), `mkdir()` removed, `serializeCache()`/`unserializeCache()` calls removed |
| 24 | `src/Actors/ActorState.php` | Logger debug calls removed, `cache->setKey()` removed, `resetTransaction()` removed, `flushCache()` removed, string concat in error messages mutated, null-safe `?->` removed |
| 12 | `src/Actors/ActorRuntime.php` | `onActivation()`/`onDeactivation()` calls removed, `\|\|`→`&&` in guard clauses, `throw` removed (just `new NotFound`), catch blocks removed, `getParameters()[0]`→`[1]`, `$arg === false`→`true` |
| 8 | `src/Client/Handlers/StateHandler.php` | Status code `204` mutated, `array_merge` key `=>`→`>`, array item removal, visibility `public`→`protected` |
| 7 | `src/State/TransactionalState.php` | Logger calls removed, error message concat mutations, `loadObject` call removed |
| 6 | `src/Client/Handlers/ActorHandler.php` | `FulfilledPromise(true)`→`false`, status code `204`→`203`/`205`/`!== 204`, visibility changes |
| 5 | `src/Actors/ActorConfig.php` | `validate()` call removed, `foreach`→`foreach []`, `class_exists`/`interface_exists` negation flipped, `getSupportedActors()` visibility changed |
| 5 | `src/Actors/ActorStateManager.php` | `instanceof`→`true`, logger calls removed, `return $states` mutated to `array_slice`, `getCacheForActor()` visibility changed |
| 5 | `src/Middleware/HttpMiddlewareConfiguration.php` | Constructor validation loops removed |
| 3 | `src/Client/Handlers/SecretsHandler.php` | `trim()` removed, visibility changes |
| 3 | `src/Helpers/IntervalHelper.php` | String concat mutations |
| 3 | `src/State/Internal/Transaction.php` | Array mutations |
| 16 | `src/PubSub/CloudEvent.php` | Logger calls and property access |
| 4 | `src/PubSub/Topic.php` | Logger calls, visibility |
| 3 | `src/PubSub/PubSubConfiguration.php` | Logger calls |
| 2 | `src/Helpers/Hydrator.php` | Type check mutations |
| 2 | `src/Consistency/Consistency.php` | Enum method mutations |

## Root Causes

1. **Logger-only code paths** (~30%) — Removing `$this->logger->debug(...)` never breaks tests. Needs log assertion layer or `@infection-ignore-all` annotations.
2. **No negative-path tests** (~25%) — `ActorConfig::validate()` has no test with invalid config. `ActorRuntime` guard clauses (class not found, not instantiable, wrong interface) untested.
3. **FileCache path concatenation** (~15%) — Path building uses `.` and `DIRECTORY_SEPARATOR` extensively but no test verifies actual file paths written to disk.
4. **Status code exact values** (~10%) — Tests mock HTTP 204 but don't assert `getStatusCode() === 204` specifically; mutation to `205` not caught.
5. **Visibility mutations** (~10%) — `public`→`protected` on async methods not caught because tests call sync wrappers.
6. **Security flag mutations** (~5%) — `unserialize(..., ['allowed_classes' => false])` mutated to `true`/`[]` without test failure.

## Next Steps

1. Add negative-path tests for `ActorConfig::validate()` (invalid class, bad partitions, missing cache class)
2. Add tests for `ActorRuntime` guard clauses (unregistered type, non-instantiable class, wrong interface)
3. Add log output assertions (or `@infection-ignore-all` on logger lines)
4. Assert status code values in handler tests rather than relying on mock response codes
5. Add `@infection-ignore-all` to FileCache path-building and string concat lines that are tested only via integration
