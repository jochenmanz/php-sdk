---
status: todo
depends_on: []
---

# 026/04 — Trim minor internal pass-throughs (`GrpcConnection`, `ConfigurationPayload`, `RouteTemplate`, `StateManager`)

Spec: [026 Test Seam Decoupling, DI Wiring & Minor Leanness](../spec.md) (Criterion **C4**).

## Outcome

Remove four small, localized internal pass-throughs and inconsistencies: `GrpcConnection::assertStatus()`, single-caller `ConfigurationPayload`, per-request `RouteTemplate` segment parsing, and `StateManager::get()`'s null-ETag coercion / inconsistent `SaveStateFailure` wrapping.

## Completion Boundary

- Point `src/PubSub/GrpcTopicEventStream.php` directly to `RpcResponse::assertStatus()` and delete the 1-line pass-through `GrpcConnection::assertStatus()` in `src/Client/Grpc/GrpcConnection.php`.
- Inline `src/AppCallback/ConfigurationPayload.php` into `src/AppCallback/ConfigurationReceiver.php` and delete `ConfigurationPayload.php`.
- Pre-compile `RouteTemplate` segments on construction in `src/AppCallback/RouteTemplate.php` instead of re-splitting on every match.
- In `src/State/StateManager.php`: preserve `$item->etag` (`null` instead of `''`) in `get()`, wrap `DaprException` into `SaveStateFailure` consistently when `$item->etag === null` in `save()`, and tighten `tests/StateTest.php:115` to `assertSame(null, $item->etag)`.

## Contracts to Preserve

- `GrpcException` semantics, `ConfigurationReceiver` PSR-15 behavior, `RouteTable` matching order, and `StateManager` public signatures.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/RpcResponseTest.php tests/StreamingSubscriptionTest.php tests/GrpcClientTest.php tests/ConfigurationReceiverTest.php tests/RouteTableTest.php tests/StateTest.php && composer analyze && composer lint
```
