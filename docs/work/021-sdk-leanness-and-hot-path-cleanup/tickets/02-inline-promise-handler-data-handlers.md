---
status: todo
depends_on: [021/01]
---

# 021/02 — Inline `PromiseHandler` calls in data & alpha handlers

Spec: [021 SDK Leanness & Hot-Path Cleanup](../spec.md) (Criterion **C1**).

## Outcome

Replace the remaining 2/3-argument `PromiseHandler::handle($promise, $map, $recover)` calls with direct `$promise->then($map, $recover)` across the 5 data & alpha handlers (30 call sites) and drop their `PromiseHandler` imports.

Depends on `021/01` for `SidecarTransport::request()`'s narrowed `PromiseInterface<ResponseInterface, \Throwable>` return type.

## Completion Boundary

- Replace all `PromiseHandler::handle(...)` calls with direct `->then(...)` and remove `use Dapr\Client\Internal\PromiseHandler;` in:
  - `src/Client/Handlers/StateHandler.php` (remaining 7 calls)
  - `src/Client/Handlers/VectorHandler.php` (9 calls)
  - `src/Client/Handlers/SearchHandler.php` (8 calls)
  - `src/Client/Handlers/BinaryStoreHandler.php` (4 calls)
  - `src/Client/Handlers/SecretsHandler.php` (2 calls)
- Leave `src/Client/Internal/PromiseHandler.php` intact until `021/03` migrates the remaining handlers.

## Contracts to Preserve

- Every `@return PromiseInterface<T>` type, fulfillment value, `409` → `false` handling in `StateHandler::trySaveAsync()`, and `204` empty-body semantics in `StateHandler` and `SecretsHandler`.
- Zero new `@mago-expect` or `@var` casts.

## Verification

```bash
composer analyze && composer lint && ./vendor/bin/phpunit -c phpunit.xml tests/StateTest.php tests/AlphaDataHandlersTest.php tests/SecretTest.php
```
