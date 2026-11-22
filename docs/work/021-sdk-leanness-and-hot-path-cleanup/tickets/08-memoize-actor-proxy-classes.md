---
status: todo
depends_on: []
---

# 021/08 — Memoize loaded actor proxy classes and clean up `InternalProxy` / `ActorTest`

Spec: [021 SDK Leanness & Hot-Path Cleanup](../spec.md) (Criterion **C5**).

## Outcome

Eliminate per-call reflection and `hash_file('xxh128', ...)` disk I/O on repeated `ActorProxy::get()` calls in the same process, remove the unused `#[\AllowDynamicProperties]` attribute from `InternalProxy`, and move the proxy cache-key invalidation test in `ActorTest` to the `ProxyClass::warm()` seam.

## Completion Boundary

- Add an in-process `$loaded` map (`array<class-string, class-string>`) in `src/Actors/Internal/ProxyClass.php` so `ProxyClass::for()` returns immediately on already-loaded interfaces without instantiating `ReflectionClass` or calling `ProxyCache::version()` / `hash_file()`.
- Remove the unused `#[\AllowDynamicProperties]` attribute from `src/Actors/Internal/InternalProxy.php`.
- Update `testTheProxyCacheKeyFollowsTheInterfaceContentsNotItsTimestamp` in `tests/ActorTest.php` to test content-based cache invalidation through `ProxyClass::warm()` instead of calling `ProxyCache::version()` directly.

## Contracts to Preserve

- Public `ActorProxy::get()` and `ProxyClass::for()` / `ProxyClass::warm()` behavior (including distinct cache directories passed to `warm()`).
- No changes to generated proxy source or `GENERATOR_VERSION` in this ticket (handled in `021/09`).

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/ActorTest.php tests/SymfonyBundleTest.php tests/LaravelProviderTest.php && composer analyze && composer lint
```
