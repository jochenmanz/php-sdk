---
status: agreed
priority: 2
depends_on: []
---

# AppCallback Internal Simplification & Unified Bridge Route Translation (Audit Tier 2)

**Source:** Cross-SDK architecture audit at revision `77ee369` (Tier 2 Ranks 5 & 6; Audit Parts 2 & 6).

- [022/01 Dissolve callback Registration classes into LazyHandler and Callbacks](tickets/01-dissolve-callback-registrations.md)
- [022/02 Inline BulkEntry and TopicPayloads into TopicCallbacks](tickets/02-inline-bulk-entry-and-topic-payloads.md)
- [022/03 Mark sidecar-owned CallbackRoutes and extract shared RouteCompiler translator](tickets/03-shared-callback-route-translator.md)
- [022/04 Switch Symfony and Laravel route bridges to the shared translator](tickets/04-switch-bridges-to-shared-route-translator.md)

## Problem

1. **Shallow internal callback scaffolding (`src/AppCallback/`):** Eleven `@internal` files (779 LOC) sit between `AppCallbacks` and `DaprAppHandler`, duplicating `dispatch()` four times (~100 LOC) across `*Registration` classes and `try/catch -> CallbackFailed` four times across `*Callbacks`, forcing 5 `@mago-expect` suppressions in `AppCallbacks.php` and a 6-file hop to trace bulk pub/sub delivery.
2. **Triplicated sidecar prefixes & Symfony/Laravel route drift:** `RouteTable`, Symfony's `DaprRouteLoader`, and Laravel's `DaprRouteRegistrar` each maintain their own sidecar prefix lists and `RouteCompiler` translation rules. Symfony's fix (`b294b8a`) for literal special characters (`a{b}`, `a{b`, `eu/orders`, `100%`) never reached Laravel, leaving Laravel with live route-compilation bugs.

## Desired Behavior & Observable Criteria

- **C1 (`022/01`):** `LazyHandler` owns once-only resolution, interface/closure validation, and `CallbackFailed` wrapping; the four `@internal` `*Registration` classes (`TopicRegistration`, `BindingRegistration`, `JobRegistration`, `InvocationRegistration`) are deleted; the 5 `@mago-expect` pragmas in `AppCallbacks.php` are gone.
- **C2 (`022/02`):** `BulkEntry` and `TopicPayloads` are inlined into `TopicCallbacks` and deleted, preserving all raw-payload base64 decoding, CloudEvent synthesis, and per-entry `RETRY` error handling.
- **C3 (`022/03`–`022/04`):** `CallbackRoute` carries an optional sidecar-owned flag (set by `RouteTable::add()`, `false` for user routes). One shared translator in `Dapr\Bridge\HttpFoundation` converts `CallbackRoute` into `Symfony\Component\Routing`-safe paths and requirements. Both `DaprRouteLoader` and `DaprRouteRegistrar` delete their duplicate `SIDECAR_PREFIXES` and regex helpers, and Laravel passes the same brace/slash/percent literal topic matrix as Symfony (including `route:cache` serializability).

## Constraints & Exclusions

- Public `CallbackRoute::__construct(array $methods, string $path, ...)` remains backwards-compatible (new parameter optional, default `false`).
- Public `DaprAppBuilder`, `DaprAppHandler`, `TopicHandler`, `InputBindingHandler`, `JobHandler`, and `InvocationHandler` contracts are unchanged.
- Excludes middleware/reentrancy pipeline redesign (Tier 3 `architect`) and `RouteTemplate` pre-compilation / `ConfigurationPayload` inlining (Tier 4).
