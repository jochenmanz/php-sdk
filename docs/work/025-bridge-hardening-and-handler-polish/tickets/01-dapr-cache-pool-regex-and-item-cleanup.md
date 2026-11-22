---
status: todo
depends_on: []
---

# 025/01 — Fix `DaprCachePool` regex false-rejection, omit unauthenticated signature, simplify `expiresAfter()`

Spec: [025 Bridge Hardening, Config Unification & Handler Polish](../spec.md) (Criterion **C1**).

## Outcome

Fix the false-rejection bug where plain strings containing serialized object patterns (e.g. `'O:3:"foo"'`) are rejected by `DaprCachePool` when unauthenticated, stop computing empty-key HMACs when `$serializationKey === null`, and replace `DaprCacheItem::intervalToSeconds()` with `DateTimeImmutable::add()`.

## Completion Boundary

- In `src/Bridge/Symfony/Cache/DaprCachePool.php`:
  - Remove the `/[OC]:\d+:"/` regex checks; reject `is_object($node)` directly inside `hasUnsupportedValue()` when `$serializationKey === null` (relying on `unserialize(..., ['allowed_classes' => false])` + `hasIncompleteValue()` on read).
  - Omit `signature` from unauthenticated envelopes when `$serializationKey === null`.
- In `src/Bridge/Symfony/Cache/DaprCacheItem.php`:
  - Replace `intervalToSeconds()` + `'now + N seconds'` parsing with `(new \DateTimeImmutable())->add($time)` and delete `intervalToSeconds()`.
- Add a regression test in `tests/DaprCacheDecodeTest.php` verifying `'O:3:"foo"'` saves and reads back cleanly without a `serializationKey`.

## Contracts to Preserve

- Codec v1 authenticated HMAC envelope format when `$serializationKey !== null`, legacy unversioned read compatibility, and zero `__serialize`/`__wakeup` invocation.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/DaprCachePoolTest.php tests/DaprCacheDecodeTest.php tests/DaprCacheWireTest.php && composer analyze && composer lint
```
