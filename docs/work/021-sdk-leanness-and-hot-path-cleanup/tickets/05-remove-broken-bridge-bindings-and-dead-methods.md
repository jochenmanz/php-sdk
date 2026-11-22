---
status: todo
depends_on: []
---

# 021/05 — Remove broken bridge cache bindings and dead bridge methods

Spec: [021 SDK Leanness & Hot-Path Cleanup](../spec.md) (Criterion **C3**).

## Outcome

Pure subtraction in the Symfony and Laravel bridges: remove the two unresolvable `CacheInterface` → `FileCache` container bindings (zero callers; crash on resolution because `FileCache` requires runtime `(ActorReference, string)`) and delete two zero-caller public methods (`DaprLockStore::waitAndSave()`, `DaprCacheItem::setHit()`).

## Completion Boundary

- Remove the `CacheInterface` / `FileCache` binding from `src/Bridge/Symfony/Resources/config/services.php`.
- Remove the `CacheInterface` / `FileCache` binding and `actorCache()` helper from `src/Bridge/Laravel/DaprServiceProvider.php`.
- Delete `waitAndSave()` from `src/Bridge/Symfony/Lock/DaprLockStore.php`.
- Delete `setHit()` from `src/Bridge/Symfony/Cache/DaprCacheItem.php`.

## Contracts to Preserve

- `PersistingStoreInterface` on `DaprLockStore` and PSR-6 `CacheItemInterface` on `DaprCacheItem`.
- All existing Symfony and Laravel container wiring and actor state tests remain green.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/SymfonyBundleTest.php tests/SymfonyActorWiringTest.php tests/LaravelProviderTest.php tests/LaravelObjectFactoryTest.php tests/DaprLockStoreTest.php tests/DaprCachePoolTest.php && composer analyze && composer lint
```
