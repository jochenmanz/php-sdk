---
status: todo
depends_on: [025/01]
---

# 025/02 — Switch `DaprCachePool` bulk ops to `getBulk()`/`deleteBulk()` and extract codec

Spec: [025 Bridge Hardening, Config Unification & Handler Polish](../spec.md) (Criterion **C1**).

## Outcome

Eliminate N+1 HTTP calls in `DaprCachePool::getItems()` and `deleteItems()` by delegating to `StateHandler::getBulk()` and `StateHandler::deleteBulk()`, and extract the envelope/graph serialization codec into an internal collaborator so `DaprCachePool` drops its `@mago-expect` complexity suppressions.

## Completion Boundary

- Extract the envelope encode/decode and value-graph validation logic from `src/Bridge/Symfony/Cache/DaprCachePool.php` into an `@internal` collaborator under `src/Bridge/Symfony/Cache/` and remove `DaprCachePool`'s `@mago-expect` suppressions (`too-many-methods`, `cyclomatic-complexity`, `kan-defect`).
- Switch `DaprCachePool::getItems()` to `StateHandler::getBulk()` and `DaprCachePool::deleteItems()` to `StateHandler::deleteBulk()`.
- Update `tests/DaprCachePoolTest.php` / `tests/DaprCacheWireTest.php` to verify bulk HTTP requests via `GuzzleTransport` instead of mocking per-key `StateHandler::get`/`delete` loops.

## Contracts to Preserve

- PSR-6 `CacheItemPoolInterface`, deferred-commit retry semantics, authenticated HMAC v1 format, and legacy unversioned reads.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/DaprCachePoolTest.php tests/DaprCacheDecodeTest.php tests/DaprCacheWireTest.php && composer analyze && composer lint
```
