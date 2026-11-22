---
status: todo
depends_on: [022/03]
---

# 022/04 — Switch Symfony and Laravel route bridges to the shared translator

Spec: [022 AppCallback & Bridge Route Translation](../spec.md) (Criterion **C3**).

## Outcome

Remove duplicated prefix lists and regex escaping from both `DaprRouteLoader` (Symfony) and `DaprRouteRegistrar` (Laravel) by delegating to the shared `Bridge\HttpFoundation` translator from `022/03`, closing Laravel's live route-compilation bugs on literal special characters (`a{b}`, `a{b`, `eu/orders`, `100%`).

## Completion Boundary

- Refactor `src/Bridge/Symfony/Routing/DaprRouteLoader.php` and `src/Bridge/Laravel/Routing/DaprRouteRegistrar.php` to use the shared translator and `CallbackRoute::$sidecarOwned`, deleting `SIDECAR_PREFIXES`, `uri()`, and `slashAcceptingPlaceholders()` from both files.
- Add the brace/slash/space/percent literal topic matrix (`a{b}`, `a{b`, `eu/orders`, `100%`) to `tests/LaravelRoutesTest.php` and `tests/LaravelRouteCacheTest.php`.

## Contracts to Preserve

- Symfony route names, priorities, `dapr` loader type, and `utf8 => false` option for non-UTF-8 bytes.
- Laravel route names (`dapr.callback.<n>`), `dapr.routes.middleware`, non-`web` group placement, and `php artisan route:cache` serializability.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/RouteTableTest.php tests/SymfonyBridgeTest.php tests/SymfonyFrameworkBundleTest.php tests/LaravelRoutesTest.php tests/LaravelRouteCacheTest.php && composer analyze && composer lint
```
