---
status: todo
depends_on: []
---

# 023/02 — Make `FileCache` directory creation lazy, `clearActor()` O(1), and clean up `ActorCacheTest`

Spec: [023 State, FileCache & PubSub Cleanup](../spec.md) (Criterion **C2**).

## Outcome

Stop `FileCache::__construct()` from eagerly creating directories on disk (eliminating create-then-delete thrashing on every `ActorRuntime::clearCache()`), replace the O(N) `scandir(sys_get_temp_dir())` calls in `FileCache::clearActor()` with O(1) ancestor stat/searchability checks, and clean up temp directories created by `ActorCacheTest`.

## Completion Boundary

- Remove `self::ensureDirectory($baseDir)` from `FileCache::__construct()` in `src/Actors/Cache/FileCache.php` (keeping `ensureDirectory()` in `serializeCache()` and reading the cache file only if it exists).
- Replace the three ancestor `scandir()` calls in `FileCache::clearActor()` / `directoryHasChild()` with O(1) `is_link`/`is_dir`/`is_executable`/`file_exists` checks that preserve all symlink, non-directory ancestor, and `0400`/`0000` permission rejections.
- Add `tearDown()` cleanup (using unique per-test paths) in `tests/ActorCacheTest.php` so repeated runs leave no directories behind in `/tmp/actor-cache/`.

## Contracts to Preserve

- `CacheInterface` signature, `FileCache` subclassing (`HostedSuspendingFileCache`, `HostedFaultyFileCache`), and every security/permission guarantee in `tests/FileCachePathsTest.php`.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/FileCachePathsTest.php tests/ActorCacheTest.php tests/ActorLifecycleTest.php tests/ActorPendingDeleteTest.php tests/HostedActorIdentityTest.php && composer analyze && composer lint
```
