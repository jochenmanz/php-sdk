---
status: todo
depends_on: [023/02]
---

# 023/03 — Make `FileCache` writes atomic and fix `FileWriter` handle leak

Spec: [023 State, FileCache & PubSub Cleanup](../spec.md) (Criterion **C2**).

## Outcome

Close the crash-truncation window on `FileCache::flushCache()` by switching from in-place `fopen('w')` truncation to atomic temp-file + `rename` inside the actor cache directory (matching `ProxyCache::store()`), and ensure file handles are always closed in `finally` on write/flush failure.

## Completion Boundary

- Update `src/Actors/Cache/FileCache.php` (`serializeCache()`) and `src/State/FileWriter.php` so writes use a unique temp file in the target directory + `rename()`, closing handles in `try`/`finally` and removing the temp file on failure.
- Preserve public `Dapr\State\FileWriter` signature while removing its unsafe non-symlink-checked `mkdir()` duplication where appropriate.
- Add tests in `tests/FileCachePathsTest.php` verifying:
  - Successful atomic replacement updates the cache file with no leftover temp files.
  - A failed write starting from a valid existing cache file leaves the original file bytes intact and readable, with no leftover temp files.

## Contracts to Preserve

- `FileCache` symlink rejection, empty-cache file deletion, `RuntimeException` on write/flush failure, and public `Dapr\State\FileWriter::write()` signature.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/FileCachePathsTest.php tests/ActorCacheTest.php tests/HostedActorIdentityTest.php && composer analyze && composer lint
```
