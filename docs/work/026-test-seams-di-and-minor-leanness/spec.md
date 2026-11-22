---
status: agreed
priority: 6
depends_on: []
---

# Test Seam Decoupling, DI Wiring & Minor Leanness (Audit Tier 4)

**Source:** Cross-SDK architecture audit at revision `77ee369` (`worth exploring` items across Parts 1, 2, 4, 5, 6).

- [026/01 Replace reflection mocks in HydratorTest and tighten weak handler/messenger assertions](tickets/01-tighten-hydrator-and-handler-tests.md)
- [026/02 Decouple containerless unit tests from DaprTests php-di setup](tickets/02-decouple-containerless-dapr-tests.md)
- [026/03 Auto-load handlers in Symfony services.php and clean up examples/config.php](tickets/03-symfony-handler-autoload-and-examples-config.md)
- [026/04 Trim minor internal pass-throughs (GrpcConnection, ConfigurationPayload, RouteTemplate, StateManager)](tickets/04-minor-internal-passthrough-cleanup.md)

## Problem

1. **Test coupling & blind spots:** Six `HydratorTest` cases mock `Reflection*` internals instead of hydrating real DTO fixtures; `JobsHandlerTest` and `CryptoHandlerTest` omit wire request assertions (`assertTrue(true)`); `DaprPubSubTransportFactoryTest` reflects private properties; 22 of 29 `DaprTests` subclasses boot a full `php-di` container unnecessarily.
2. **Manual DI handler boilerplate:** Adding a building block to `DaprClient` requires manual synchronized registration in `services.php`, `DaprServiceProvider.php`, and `examples/config.php` (where `BinaryStoreHandler`/`SearchHandler`/`VectorHandler` were missed while stale overrides remained).
3. **Small internal pass-throughs & minor bugs:** `GrpcConnection::assertStatus()` is a 1-line pass-through to `RpcResponse::assertStatus()`, `ConfigurationPayload` is a single-caller 88-line file, `RouteTemplate` re-parses segments per request, and `StateManager::get()` coerces missing-key `null` ETags to `''` while `StateManager::save()` wraps `DaprException` into `SaveStateFailure` only on the ETag branch.

## Desired Behavior & Observable Criteria

- **C1 (`026/01`):** `HydratorTest` uses real DTO fixtures instead of mocked `Reflection*` internals; `JobsHandlerTest` and `CryptoHandlerTest` assert wire HTTP method/URI/headers/body; `DaprPubSubTransportFactoryTest` asserts observable transport behavior without private-property reflection.
- **C2 (`026/02`):** A minimal containerless HTTP-mock test helper replaces unnecessary `DaprTests` inheritance across containerless handler and workflow tests (`OrchestrationExecutorTest`, `WorkflowRuntimeTest`, `RegistryTest`, and containerless Part-1 handler tests).
- **C3 (`026/03`):** Symfony `services.php` loads `Dapr\Client\Handlers\*` via `$services->load(...)` (keeping the single `ActorHandler` override), and `examples/config.php` removes stale overrides and includes all handlers.
- **C4 (`026/04`):** `GrpcTopicEventStream` calls `RpcResponse::assertStatus()` directly (removing `GrpcConnection::assertStatus()`), `ConfigurationPayload` is inlined into `ConfigurationReceiver`, `RouteTemplate` pre-compiles segments on construction, `StateManager::get()` preserves `null` ETag (with `assertSame(null, ...)` in `StateTest`), and `StateManager::save()` wraps `SaveStateFailure` consistently on both branches.

## Constraints & Exclusions

- Public `DaprTests` remains intact for tests that genuinely exercise `examples/config.php` php-di wiring.
- Excludes speculative items (`src/Helpers/` moves, `Dapr\Client\` DTO reorganization, unmeasured hosted-actor reflection memoization, merging Symfony/Laravel callback controllers).
