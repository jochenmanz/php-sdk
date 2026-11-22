---
status: todo
depends_on: [021/05]
---

# 030/08 — Reshape `DaprLockStore` to a fixed lease with `SETNX`-faithful tests

Spec: [030 Pre-2.0 Public Surface Retirement & Alignment](../spec.md) (Decision **D4**).

## Outcome

Make `DaprLockStore` work with Symfony's default `LockFactory::createLock($resource)` (`ttl: 300`) against Dapr's non-reentrant `SETNX` lock API by introducing a fixed `float $lease = 300.0` constructor option and never calling `TryLock` twice inside `putOffExpiration()`.

## Completion Boundary

- In `src/Bridge/Symfony/Lock/DaprLockStore.php`:
  - Replace `DEFAULT_TTL` with constructor parameter `float $lease = 300.0`.
  - Record absolute deadline in `save()`, skip sidecar calls when already held with lease left, and re-attempt `TryLock($lease)` after deadline expiry.
  - In `putOffExpiration($ttl)`: never call the sidecar; throw `LockAcquiringException` if `$ttl > $lease`, otherwise clamp key lifetime to `min($ttl, remaining lease)`.
  - Check stored deadline in `exists()`.
- In `tests/DaprLockStoreTest.php`: replace the always-true mock with a `SETNX`-faithful fake refusing a second `TryLock` while held; test default `createLock('r')->acquire()` (1 `lock()` call), `ttl: 600` throwing `LockAcquiringException`, and refresh after lease expiry throwing `LockExpiredException`.
- Document the fixed lease in `CHANGELOG.md` and `docs/hosting.md`.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/DaprLockStoreTest.php && composer analyze && composer lint
```
