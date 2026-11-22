---
status: todo
depends_on: []
---

# 021/01 — Narrow `SidecarTransport` and remove 1-arg `PromiseHandler` passthroughs + stale `wait()` locals

Spec: [021 SDK Leanness & Hot-Path Cleanup](../spec.md) (Criterion **C1**).

## Outcome

Narrow `SidecarTransport::request()`'s rejection type so direct `->then(...)` chains type-check cleanly under Mago, eliminate all 12 wasted 1-argument `PromiseHandler::handle(...)` calls (which allocate an unnecessary child `Promise` per request), and inline the 7 stale `@mago-expect lint:inline-variable-return` `wait()` locals.

## Completion Boundary

- Update `src/Client/Transport/SidecarTransport.php`: narrow `request()`'s `@return` docblock from `PromiseInterface<ResponseInterface>` to `PromiseInterface<ResponseInterface, \Throwable>`.
- Replace the 12 single-argument `PromiseHandler::handle($this->transport->request(...))` calls with direct `return $this->transport->request(...);` across:
  - `src/Client/Handlers/InvokeHandler.php` (1 call)
  - `src/Client/Handlers/PubSubHandler.php` (1 call)
  - `src/Client/Handlers/SidecarHandler.php` (1 call)
  - `src/Client/Handlers/StateHandler.php` (4 calls)
  - `src/Client/Handlers/WorkflowHandler.php` (5 calls)
- Inline the 7 stale `wait()` temporary variables and delete their `@mago-expect lint:inline-variable-return` comments in:
  - `src/Client/Handlers/WorkflowHandler.php` (2 locals)
  - `src/Client/Handlers/PubSubHandler.php` (1 local)
  - `src/Client/Handlers/CryptoHandler.php` (2 locals)
  - `src/Client/Handlers/StateHandler.php` (2 `wait()` locals; keep the `JsonHelper::decode()` suppression)
- Leave `src/Client/Internal/PromiseHandler.php` intact for `021/02` and `021/03`.

## Contracts to Preserve

- Every public handler signature, `@return PromiseInterface<T>` type, fulfillment value, and rejection exception (`DaprException`, `SidecarUnavailable`).
- Zero new `@mago-expect` or `@var` casts.

## Verification

```bash
composer analyze && composer lint && composer test
```
