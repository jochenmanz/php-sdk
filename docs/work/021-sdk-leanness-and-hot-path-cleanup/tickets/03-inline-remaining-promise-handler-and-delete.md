---
status: todo
depends_on: [021/01, 021/02]
---

# 021/03 — Inline remaining `PromiseHandler` calls and delete `PromiseHandler`

Spec: [021 SDK Leanness & Hot-Path Cleanup](../spec.md) (Criterion **C1**).

## Outcome

Replace the remaining 29 `PromiseHandler::handle(...)` calls across the other 12 HTTP handlers with direct `->then(...)`, delete `src/Client/Internal/PromiseHandler.php`, and remove its stale note from `AGENTS.md`.

Depends on `021/01` (narrowed `SidecarTransport` docblock) and `021/02` (data/alpha handlers migrated so `PromiseHandler.php` has zero remaining callers).

## Completion Boundary

- Replace all remaining `PromiseHandler::handle(...)` calls with direct `->then(...)` and remove `use Dapr\Client\Internal\PromiseHandler;` in:
  - `src/Client/Handlers/ActorHandler.php` (8)
  - `src/Client/Handlers/ConfigurationHandler.php` (4)
  - `src/Client/Handlers/JobsHandler.php` (3)
  - `src/Client/Handlers/CryptoHandler.php` (3)
  - `src/Client/Handlers/MetadataHandler.php` (2)
  - `src/Client/Handlers/LockHandler.php` (2)
  - `src/Client/Handlers/WorkflowHandler.php` (2)
  - `src/Client/Handlers/SidecarHandler.php` (1)
  - `src/Client/Handlers/PubSubHandler.php` (1)
  - `src/Client/Handlers/InvokeHandler.php` (1)
  - `src/Client/Handlers/ConversationHandler.php` (1)
  - `src/Client/Handlers/BindingHandler.php` (1)
- Delete `src/Client/Internal/PromiseHandler.php`.
- Remove the stale `PromiseHandler::handle()` sentence from `AGENTS.md`.

## Contracts to Preserve

- Every `@return PromiseInterface<T>` type, fulfillment value, and error-recovery path (including `PubSubHandler::publishBulkAsync()`).
- Zero references to `PromiseHandler` anywhere in `src/` or `tests/`.

## Verification

```bash
composer analyze && composer lint && composer test
```
