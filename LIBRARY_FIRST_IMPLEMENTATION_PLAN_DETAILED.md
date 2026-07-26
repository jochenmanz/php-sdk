# Library-First Refactor Plan (Detailed)

## 1. Purpose

This document defines a detailed execution plan for converting the PHP SDK into a library-first architecture while preserving current behavior and enabling future Symfony bundle and Laravel package integrations.

This plan expands on:
- `LIBRARY_FIRST_IMPLEMENTATION_PLAN.md`
- `adr/0001-library-first-core-and-bootstrap-boundary.md`
- `adr/0002-keep-psr7-transport-boundary-for-now.md`

## 2. Scope and Constraints

### In scope
- Move process/runtime side effects out of core service code.
- Replace string-key-heavy config contracts with typed configuration objects.
- Preserve PSR-7/PSR-15 transport boundary.
- Provide frameworkless reference bootstrap for examples/e2e.
- Prepare clean seams for future Symfony/Laravel integration packages.

### Out of scope (for this refactor)
- Implementing Symfony bundle/package.
- Implementing Laravel package.
- Replacing PSR-7/PSR-15.
- Broad feature redesign of workflow/actor behavior beyond required seam changes.

### Guardrails
1. No breaking public API changes without explicit migration path.
2. Side effects in `src/lib` only when justified and reviewed.
3. Every slice ships with focused tests and clear rollback strategy.
4. Stop after each slice for review before proceeding.

## 3. Baseline Architecture (Current)

### Side-effect hotspots
- Global error handling/process mutation in `App::create()`.
- SAPI-specific emission via `SapiEmitter` directly from core paths.
- Runtime bootstrap assumptions in static creation/wiring paths.

### Config hotspots
- String-keyed config values in `src/config.php` coupled to constructor parameter names.
- Drift risk between config key naming and class property/parameter naming.

### Strengths to preserve
- Existing PSR-7/PSR-15 flow.
- Existing test suite behavior.
- Backward-compatible frameworkless usage and examples.

## 4. Target Architecture

### Core
- Framework-agnostic services in `src/lib`.
- Typed configuration objects injected into services.
- Core request/response orchestration independent of global request/response state.

### Host/runtime layers
- Frameworkless example bootstrap owns environment and emission behavior.
- Future Symfony/Laravel integrations own DI registration and lifecycle.

## 5. Workstreams

## WS-A: Typed Configuration Contracts
Goal: remove fragile string-key constructor coupling.

### A1 (completed): actor runtime typed config
Delivered:
- `src/lib/Actors/ActorRuntimeConfiguration.php`
- Wiring updates in `src/config.php`
- `ActorRuntime` uses typed config for actor cache class resolution.

Validation:
- `tests/ActorConfigTest.php`
- `tests/ActorTest.php`

### A2: HTTP middleware/app typed config
Targets:
- New typed config objects (proposed):
  - `HttpMiddlewareConfiguration`
  - `AppRuntimeConfiguration` (or equivalent naming)
- Replace direct dependence on `dapr.http.middleware.request` and `dapr.http.middleware.response` string-key arrays in core paths with typed config injection.

Files likely touched:
- `src/lib/App.php`
- `src/config.php`
- middleware defaults under `src/lib/Middleware/Defaults`

Acceptance criteria:
1. App can resolve request/response middleware chains via typed configuration object.
2. Existing config keys still supported as compatibility aliases.
3. Existing middleware behavior unchanged in tests.

Validation:
- app/router/middleware tests plus selected e2e paths.

Rollback:
- retain previous string-key resolution behind temporary adapter/factory.

### A3: pubsub/subscription typed config
Targets:
- Introduce typed pubsub configuration object for default pubsub and subscription registration.

Files likely touched:
- `src/config.php`
- pubsub classes in `src/lib/PubSub`
- tests related to subscriptions/publish paths.

Acceptance criteria:
1. Subscriptions resolved through typed config service.
2. Existing examples continue working with legacy keys.

## WS-B: Core Side-Effect Extraction
Goal: core library should not own process-wide side effects.

### B1: isolate `App::create()` side effects
Targets:
- Remove or gate:
  - `error_reporting(...)`
  - `ini_set(...)`
  - `set_error_handler(...)`
  - `die()`
- Keep behavior through frameworkless bootstrap adapter path.

Files likely touched:
- `src/lib/App.php`
- frameworkless entrypoint/example bootstrap files.

Acceptance criteria:
1. `App::create()` focuses on wiring only.
2. Any process-wide error policy sits outside core class.
3. Existing behavior remains available via frameworkless bootstrap path.

Validation:
- app behavior tests + selected examples smoke test.

### B2: ensure request-source consistency
Targets:
- Ensure core run/dispatch path does not unexpectedly re-source request from globals where not intended.

Files likely touched:
- `src/lib/App.php`

Acceptance criteria:
1. Core request flow behaves deterministically with injected request.
2. No hidden request source switches in pure service execution path.

## WS-C: Frameworkless Reference Host
Goal: provide explicit, minimal host implementation for examples/e2e.

### C1: bootstrap package structure
Targets:
- Add a frameworkless bootstrap path under examples (or dedicated host folder) that:
  - builds container
  - loads typed config
  - executes app request/response cycle
  - handles SAPI emission

Files likely touched:
- `examples/` (new/updated frameworkless entrypoints)
- optionally `src/index.php` if retained as compatibility shim.

Acceptance criteria:
1. examples/e2e run without hidden runtime assumptions in core classes.
2. bootstrap code is explicit and minimal.

Validation:
- example smoke run + e2e path.

## WS-D: Framework Integration Seams (Preparation)
Goal: define contracts and extension points for future Symfony/Laravel packages.

### D1: DI registration map
Deliverable:
- Explicit service map listing required bindings and typed config services.

### D2: HTTP integration seam
Deliverable:
- Expected entrypoint contract (request in, response out) and middleware interaction points.

Acceptance criteria:
1. No framework-specific assumptions remain in core.
2. Required integration docs are sufficient to implement external packages.

## 6. Slice Plan and Sequence

### Slice 1 (completed)
- WS-A1.

### Slice 2
- WS-A2 + lightweight compatibility adapters.

### Slice 3
- WS-A3 + selected pubsub compatibility wiring.

### Slice 4
- WS-B1 + WS-B2.

### Slice 5
- WS-C1.

### Slice 6
- WS-D1 + WS-D2 (documentation and seam verification).

## 7. Compatibility Strategy

### During migration
- Keep legacy config keys in `src/config.php` as aliases.
- New typed config objects are primary path; legacy keys map into them.
- Emit deprecation notices only after slice stabilization (optional, not mandatory in first pass).

### Deprecation window
- Define timeline once Symfony/Laravel integrations are prototyped.
- Remove aliases only in a major release.

## 8. Validation Matrix

Per slice checks:
1. `php -l` on touched PHP files.
2. Focused phpunit suites tied to touched subsystem.
3. Relevant Rector dry-run profile for touched files (if applicable).
4. Optional smoke run of representative example path.

Recommended focused suites:
- actors: `tests/ActorConfigTest.php`, `tests/ActorTest.php`
- app/middleware: corresponding unit/integration tests
- pubsub: subscription/publish tests
- workflow: runtime/orchestration tests where impacted

## 9. Risk Register

1. Hidden coupling through container string keys.
Mitigation: introduce typed config + compatibility mapping.

2. Behavioral drift in examples during side-effect extraction.
Mitigation: add frameworkless reference bootstrap before removing compatibility paths.

3. Scope creep into framework package implementation.
Mitigation: defer Symfony/Laravel concrete package work; keep this phase seam-focused.

4. Public API regressions in app creation and config wiring.
Mitigation: compatibility aliases + slice-by-slice review gates.

## 10. Rollback Strategy

For each slice:
1. Keep changes isolated to focused files.
2. Preserve old code paths behind temporary adapters when feasible.
3. Revert only the current slice if tests fail or behavior drifts.

## 11. Ownership and Review Cadence

- Each slice should end with:
  1. Change summary
  2. test evidence
  3. explicit approval checkpoint

- No next-slice implementation starts before review approval.

## 12. Immediate Next Step

Proceed with Slice 2 (WS-A2):
- Introduce typed HTTP middleware/app runtime configuration objects.
- Wire `App` to consume typed middleware config while keeping legacy key compatibility.
- Validate with focused app/middleware tests.
