---
status: todo
depends_on: []
---

# 022/03 — Mark sidecar-owned `CallbackRoute`s and extract shared `RouteCompiler` translator

Spec: [022 AppCallback & Bridge Route Translation](../spec.md) (Criterion **C3**).

## Outcome

Give `RouteTable` / `CallbackRoute` single ownership of which routes are sidecar-owned (eliminating duplicated `SIDECAR_PREFIXES` lists), and extract a single `Symfony\Component\Routing`-safe path/requirements translator into `Dapr\Bridge\HttpFoundation`.

## Completion Boundary

- Add an optional `bool $sidecarOwned = false` property/parameter to `src/AppCallback/CallbackRoute.php`. Preserve the distinction in `src/AppCallback/RouteTable.php` (note `addUserRoute()` delegates to `add()` at line 71): sidecar routes registered via `add()` carry `$sidecarOwned = true`, while user routes registered via `addUserRoute()` carry `$sidecarOwned = false`.
- Extract the literal-escaping and placeholder-requirement translation logic from `src/Bridge/Symfony/Routing/DaprRouteLoader.php` into a focused internal/shared class under `src/Bridge/HttpFoundation/` (handling `%2F` in sidecar placeholders and literal `{`, `}`, `%`, spaces, and slashes in user-defined routes).
- Add focused unit tests covering both registration paths (`add()` vs `addUserRoute()` verifying `$sidecarOwned`) and both sidecar placeholders (`%2F`) and special-character literal topic/binding paths (`a{b}`, `a{b`, `eu/orders`, `orders `, `cost$`, `100%`).

## Contracts to Preserve

- Backwards-compatible `CallbackRoute::__construct(array $methods, string $path, bool $sidecarOwned = false)`.
- All existing `RouteTableTest` and `DaprAppHandlerTest` behavior.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/RouteTableTest.php tests/SymfonyBridgeTest.php && composer analyze && composer lint
```
