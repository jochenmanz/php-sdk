---
status: todo
depends_on: []
---

# 021/06 — Fix `ActorProxyCacheWarmer` to write into staging `$cacheDir`

Spec: [021 SDK Leanness & Hot-Path Cleanup](../spec.md) (Criterion **C3**).

## Outcome

Fix `ActorProxyCacheWarmer::warmUp()` so Symfony `cache:clear` writes warmed actor proxy files into the staging `$cacheDir . '/dapr/proxies'` passed to `warmUp()` instead of overwriting the active `%kernel.cache_dir%/dapr/proxies`.

## Completion Boundary

- Update `src/Bridge/Symfony/Cache/ActorProxyCacheWarmer.php` so `warmUp(string $cacheDir, ?string $buildDir = null)` warms proxies into `$cacheDir . '/dapr/proxies'` (removing the unused `$proxyCacheDir` constructor parameter).
- Update `ActorProxyCacheWarmer` service wiring in `src/Bridge/Symfony/Resources/config/services.php` (and `DaprExtension.php` if it passes `$proxyCacheDir`).
- Update `tests/SymfonyBundleTest.php` to verify that calling `warmUp($stagingDir)` writes generated proxy files under `$stagingDir . '/dapr/proxies'` rather than `$kernel->getCacheDir()`.

## Contracts to Preserve

- `CacheWarmerInterface` contract (`isOptional(): true`, `warmUp()` returns `[]`).
- `ActorProxy` runtime cache directory configuration in `DaprExtension` / `services.php` remains unchanged.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/SymfonyBundleTest.php tests/SymfonyFrameworkBundleTest.php && composer analyze && composer lint
```
