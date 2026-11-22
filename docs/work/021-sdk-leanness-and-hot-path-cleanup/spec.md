---
status: agreed
priority: 1
depends_on: []
---

# SDK Leanness & Hot-Path Cleanup (Audit Tier 1)

**Source:** Cross-SDK architecture audit at revision `77ee369` (`main`, `2.0.0 (unreleased)`).

- [021/01 Narrow SidecarTransport and remove 1-arg PromiseHandler passthroughs + stale wait locals](tickets/01-sidecar-transport-and-passthrough-promises.md)
- [021/02 Inline PromiseHandler calls in data & alpha handlers](tickets/02-inline-promise-handler-data-handlers.md)
- [021/03 Inline remaining PromiseHandler calls and delete PromiseHandler](tickets/03-inline-remaining-promise-handler-and-delete.md)
- [021/04 Subtract dead core SDK classes](tickets/04-subtract-dead-core-classes.md)
- [021/05 Remove broken bridge cache bindings and dead bridge methods](tickets/05-remove-broken-bridge-bindings-and-dead-methods.md)
- [021/06 Fix ActorProxyCacheWarmer to write into staging cacheDir](tickets/06-fix-actor-proxy-cache-warmer-staging-dir.md)
- [021/07 Remove redundant JSON passes in Transaction](tickets/07-transaction-single-pass-json.md)
- [021/08 Memoize loaded actor proxy classes and clean up InternalProxy / ActorTest](tickets/08-memoize-actor-proxy-classes.md)
- [021/09 Unify actor proxy dispatch at codegen and remove runtime reflection](tickets/09-unify-actor-proxy-codegen.md)

## Problem

Across the Dapr PHP SDK at `77ee369`, four high-signal internal areas carry avoidable indirection, dead code, or repeated hot-path work without protecting any behavioral seam:

1. **Empty promise pass-through (`src/Client/Internal/PromiseHandler.php`):** After error translation moved into `GuzzleTransport`, `PromiseHandler::handle()` became a 1-line pass-through (`$promise->then($map, $recover)`). All 17 HTTP handlers still route 71 calls through it—including 12 single-argument calls that allocate an extra child `Promise` per request—and 7 blocking methods retain stale `@mago-expect lint:inline-variable-return` locals.
2. **Dead code & broken bridge bindings:** Four zero-caller classes (`src/Attributes/FromBody.php`, `src/Actors/Internal/KeyResponse.php`, `src/Client/DaprResponse.php`, `src/Workflow/Runtime/TaskOutcome.php`), two zero-caller bridge methods (`DaprLockStore::waitAndSave()`, `DaprCacheItem::setHit()`), and two broken `CacheInterface` → `FileCache` container bindings (in Symfony `services.php` and Laravel `DaprServiceProvider.php`) remain in `src/`. Separately, `ActorProxyCacheWarmer::warmUp()` ignores Symfony's `$cacheDir` staging argument during `cache:clear`.
3. **Redundant JSON round-trips in `Dapr\State\Transaction`:** `Transaction::getTransaction()` runs `JsonHelper::decode(JsonHelper::encode(...))` on every non-null value, and `Transaction::merge()` calls `getTransaction()`. Actor turns perform 5 JSON passes (and `TransactionalState::commit()` performs 3) instead of 1 at the HTTP handler boundary, and the intermediate round-trip turns empty objects (`new \stdClass()`) into JSON arrays (`[]`) instead of `{}`.
4. **Per-call reflection and disk hashing in actor proxies:** `ProxyClass::for()` instantiates `ReflectionClass` and runs `hash_file('xxh128', ...)` on every interface and super-interface file on every `ActorProxy::get()` call before checking whether the class is already loaded. On every remote RPC call, `InternalProxy::invokeRemote()` allocates a fresh `ReflectionClass` to re-read parameter count, HTTP verb attributes, and return type. Dispatch rules are split across `ProxyMethod`, `TypeDeclaration`, and `InternalProxy`.

## Desired Behavior & Observable Criteria

### C1 — Direct typed promises in HTTP handlers (`021/01`–`021/03`)
- `SidecarTransport::request()` declares `@return PromiseInterface<ResponseInterface, \Throwable>`.
- `src/Client/Internal/PromiseHandler.php` is deleted.
- The 12 single-argument passthrough calls return `$this->transport->request(...)` directly without allocating an extra child `Promise`.
- The remaining 59 mapping/recovery calls invoke `->then(...)` directly.
- The 7 stale `@mago-expect lint:inline-variable-return` locals around `->wait()` in blocking handler twins are removed (leaving `StateHandler.php:494`, which suppresses `JsonHelper::decode()`).
- Every public handler signature, `@return PromiseInterface<T>` type, fulfillment value, and rejection exception (`DaprException`, `SidecarUnavailable`, `409` → `false`, bulk-publish error recovery) is unchanged.
- `AGENTS.md` is updated to remove the stale `PromiseHandler::handle()` note.

### C2 — Dead core SDK classes removed (`021/04`)
- `src/Attributes/FromBody.php` (and empty `src/Attributes/`), `src/Actors/Internal/KeyResponse.php`, `src/Client/DaprResponse.php`, and `src/Workflow/Runtime/TaskOutcome.php` are deleted.
- `ActorHandler::getActorStateAsync()` and `tests/ActorStateTest.php` use HTTP status literals `200` and `204` directly (matching all sibling methods in `ActorHandler`).
- `AGENTS.md` removes any stale reference to `TaskOutcome`.

### C3 — Bridge cache bindings, dead methods, and `ActorProxyCacheWarmer` fixed (`021/05`–`021/06`)
- Broken `CacheInterface` / `FileCache` container bindings are removed from `src/Bridge/Symfony/Resources/config/services.php` and `src/Bridge/Laravel/DaprServiceProvider.php` (along with `DaprServiceProvider::actorCache()`).
- Unused `DaprLockStore::waitAndSave()` and `DaprCacheItem::setHit()` are removed.
- `ActorProxyCacheWarmer::warmUp(string $cacheDir, ?string $buildDir = null)` writes warmed proxies to `$cacheDir . '/dapr/proxies'` so Symfony `cache:clear` populates the staging directory rather than the old cache directory.
- Verified by a test warming into a staging `$cacheDir` distinct from `$kernel->getCacheDir()`.

### C4 — Single-pass JSON serialization in `Transaction` (`021/07`)
- `Transaction::merge()` combines internal entries directly without invoking `getTransaction()`.
- `Transaction::getTransaction()` returns pending operations without running `JsonHelper::decode(JsonHelper::encode(...))` on values, and `Transaction` no longer depends on `JsonHelper`.
- Wire payloads emitted by `StateHandler` and `ActorHandler` remain identical for scalars, arrays, objects, enums, and dates, while empty objects (`new \stdClass()`, `(object) []`) serialize as `{}` instead of `[]`.
- Operation ordering, last-write-wins per key, duplicate-key rejection in `merge()`, and `hasPendingDelete()` are preserved.

### C5 — Codegen-unified, reflection-free actor proxies with in-process memoization (`021/08`–`021/09`)
- `ProxyClass::for()` memoizes loaded `$interface => $class` in-process so repeated `ActorProxy::get()` calls skip reflection and `hash_file()` disk reads.
- Content-based cache-key invalidation in `tests/ActorTest.php` is verified at the `ProxyClass::warm()` seam rather than calling `ProxyCache::version()` directly.
- `ProxyClass` is the single owner of static interface-method dispatch rules (`static`, `RUNTIME_ONLY`, `> 1` parameters, `getId`/`getType`, HTTP verb attributes `Get`/`Post`/`Put`/`Delete`, `void`/`never`, and optional DTO hydration target class).
- Single-caller internal helpers `src/Actors/Internal/ProxyMethod.php` and `src/Actors/Internal/TypeDeclaration.php` are dissolved into `ProxyClass`.
- `InternalProxy` performs zero reflection at RPC call time, drops unused `#[\AllowDynamicProperties]`, and rejects undeclared calls in `__call()` directly with `BadMethodCallException`.
- `ProxyClass::GENERATOR_VERSION` is bumped from `'2'` to `'3'` so stale v2 cached files on disk are never loaded against the new `InternalProxy::invokeRemote()` contract.

## Constraints & Exclusions

- **Compatibility:** The SDK is on `2.0.0 (unreleased)`. Public contracts documented in `docs/` (`ActorProxy`, `DaprClient`, all 17 handlers, `Transaction`, `PersistingStoreInterface`, PSR-6 `CacheItemInterface`) remain intact.
- **No `eval()`:** Actor proxies remain file-backed and opcache-friendly via `ProxyCache`.
- **Static analysis & lint:** Every ticket must pass `composer analyze`, `composer lint`, and `composer test` with zero new `@mago-expect` suppressions.
- **Exclusions (deferred to later specs):**
  - `AppCallback` internal wrapper collapse, `CallbackRoute` bridge unification, `StateManager`/`TransactionalState` staged loading, `TaskHubGrpcWorker` sidecar port, `FileCache` O(1) `clearActor()`, `DaprCachePool` hardening, and Tier 3 `architect` items (middleware pipeline, `SidecarTransport` retry metadata, retiring `HistoryEventArrays` / `PubSubConfiguration` / `dapr.grpc_port` / `dapr.log_level` / `dapr.state.default_store`).
