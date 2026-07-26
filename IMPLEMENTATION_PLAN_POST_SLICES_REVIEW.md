# Implementation Plan: Post Slice 1-5 Strict Review

- Date: 2026-07-24
- Scope reviewed: commits after `82c7283` on branch `feat/php-version-bump`, handover notes, and current code state
- Objective: maximize library quality (readability, maintainability, correctness, clear boundaries)

## 1. Executive Summary

Slices 1-5 delivered meaningful progress (typed config VOs, side-effect extraction from `App::create()`, frameworkless bootstrap, PSR-7 retained). However, critical architecture and maintainability issues remain in core flow, naming consistency, lifecycle ownership, and folder structure.

This plan is intentionally strict and implementation-oriented. It is organized by severity and then by executable slices.

## 2. Highest-Priority Findings (with Evidence)

## F1 (Critical): Route registration side effect still in request path

`App` still calls `addDaprRoutes($this)` inside runtime request execution methods.

Evidence:
- `src/lib/App.php`: in `start()` and in `process()`

Why this is critical:
- Request handling should be pure relative to route table state.
- Re-registering routes per request increases hidden state mutation and complicates framework embedding.
- Violates single-responsibility boundaries between bootstrap/route setup and request execution.

Required change:
- Introduce idempotent route initialization guard or explicit one-time route registration API.
- Prefer explicit `registerDefaultRoutes()` in bootstrap layer.

## F2 (Critical): Core still directly depends on SAPI emitter and start path

`App` constructor includes `SapiEmitter` and `start()` remains a SAPI-centric orchestration path.

Evidence:
- `src/lib/App.php` constructor injects `Dapr\Http\SapiEmitter`
- `src/lib/App.php::start()` still uses `ServerRequest::fromGlobals()` fallback and emits directly

Why this is critical:
- Core library remains partially host-coupled.
- Symfony/Laravel packages should not require SAPI emitter in core app service.

Required change:
- Move SAPI emission and globals request sourcing out of `App` into frameworkless host/bootstrap.
- Keep `App::process()` as primary entry and mark `start()` as compatibility facade only.

## F3 (High): Request lifecycle leakage in `run()` and container mutation model

`run()` pulls request from container but does not use `$request` local; behavior depends on side effects from `handleRequest()`.

Evidence:
- `src/lib/App.php::run()`

Why this is high risk:
- Hidden coupling between methods through mutable container state.
- Harder to reason about in framework adapters and tests.

Required change:
- Make request/response context explicit in invocation path.
- Remove dead local request variable and enforce explicit parameter flow.

## F4 (High): Workflow runtime and app runtime remain disconnected systems

Workflow worker lifecycle is separate from app lifecycle by design, but no explicit composition layer exists.

Evidence:
- `src/lib/Workflow/Runtime/TaskHubGrpcWorker.php` and frameworkless bootstrap do not compose app+worker policies.

Why this matters:
- Operational complexity and ambiguity for users.
- Missing unified hosting conventions (especially for package integrations).

Required change:
- Introduce hosting guidance and optional host-level orchestrator to run app and worker in coordinated modes (not inside core service classes).

## F5 (High): Process-global mutable static state in Actor token flow

Evidence:
- `src/lib/Middleware/Defaults/ActorToken.php`: `public static array $token`
- `src/lib/Client/DaprHttpClient.php`: reads static token by reference into headers

Why this is high risk:
- Implicit global mutable state, difficult test isolation, unsafe for future concurrency models.

Required change:
- Replace static state with request-scoped token provider service.
- Inject provider into middleware/client composition paths.

## F6 (Medium): Lifecycle side effect in client shutdown

Evidence:
- `src/lib/Client/DaprHttpClient.php::shutdown()` uses `register_shutdown_function`

Why this is medium risk:
- Host lifecycle ownership should stay with runtime host/framework, not SDK client internals.

Required change:
- Split into explicit immediate shutdown operation and host-managed deferred shutdown policy.

## F7 (Medium): Config validation is still weak despite typed VOs

VOs are added, but `src/config.php` remains string-key primary with no strict validation.

Evidence:
- `src/config.php` default keys still source all typed config construction.

Why this matters:
- Invalid values can pass until runtime behavior fails.

Required change:
- Add validation layer at VO construction boundaries.
- Fail fast on invalid types/ranges/class-string constraints.

## F8 (Medium): Naming consistency regressions and mixed conventions in route handler vars

Route closures use snake_case parameter names (`$actor_type`, etc.) while rest of code is camelCase.

Evidence:
- `src/lib/App.php` route handlers

Why this matters:
- Reduces readability and increases accidental drift in future refactors.

Required change:
- Standardize to camelCase internally; map route params explicitly where needed.

## F9 (Medium): `Workflow/Runtime` folder combines protocol-generated code and hand-written orchestration logic

Evidence:
- `src/lib/Workflow/Runtime/` contains generated proto artifacts and runtime orchestration classes together.

Why this matters:
- Violates cohesion and complicates maintenance/reviews.
- Generated code churn obscures handcrafted architecture changes.

Required change:
- Move generated protocol classes under a dedicated subtree, e.g.:
  - `src/lib/Workflow/Transport/Grpc/Generated/`
  - keep handwritten runtime orchestration in `src/lib/Workflow/Runtime/Core/`

## F10 (Medium): Subscriptions instantiation still DI-closure-centric

Evidence:
- `src/config.php` builds `Subscriptions` through container closure and key-backed config.

Why this matters:
- Keeps domain model tied to container wiring details.

Required change:
- Shift to typed config factory with explicit constructor mapping and validation.

## 3. Structural Refactor Proposal (Folders and Naming)

## 3.1 Proposed top-level domain structure under `src/lib`

- `App/`
  - `AppKernel.php` (or keep `App.php` but make it transport-agnostic)
  - `Routing/`
  - `Invocation/`
- `Configuration/`
  - `AppConfiguration.php`
  - `ActorsConfiguration.php`
  - `PubSubConfiguration.php`
  - `HttpMiddlewareConfiguration.php`
  - validators/builders
- `Hosting/` (optional, frameworkless host primitives only)
  - `Sapi/`
- `Workflow/`
  - `Runtime/Core/` (handwritten orchestration logic)
  - `Transport/Grpc/Generated/` (proto-generated)
  - `Transport/Grpc/Client/` (handwritten adapters)

Rationale:
- Co-locate things that change together.
- Separate generated transport artifacts from domain runtime logic.
- Keep host/runtime concerns distinct from core services.

## 3.2 Naming cleanup conventions

- Prefer camelCase for local variables/params/properties.
- Keep wire-format keys and route placeholders as protocol concerns only.
- Avoid snake_case inside service logic unless mirroring exact protocol field names in mappers.

## 4. SOLID and Design Guidance (Pragmatic)

- Do not introduce interfaces by default.
  - Add interfaces only for real alternate implementations or test seams with demonstrated value.
- Keep cohesive logic together.
  - Avoid over-splitting single-use logic into tiny classes.
- Separate side effects from pure logic.
  - Side-effect wrappers are valid boundaries (bootstrap/host), not required in every class.
- Prefer explicit dependencies over ambient container/global state.

## 5. Implementation Slices (Post S1-S5)

## Slice 6: Stabilize `App` core request path (Critical)

Changes:
1. Remove direct route registration from request methods.
2. Introduce one-time registration API (or idempotent guard).
3. Make `run()` invocation context explicit and remove hidden request dependency.

Files:
- `src/lib/App.php`
- tests covering app routing/invocation

Acceptance:
- no route table mutation per request
- `process()` deterministic for same input

## Slice 7: Finish side-effect extraction from core app service (Critical)

Changes:
1. Remove SAPI emitter dependency from core `App` constructor.
2. Keep `start()` as compatibility wrapper delegating to host helper, or deprecate.
3. Move globals request sourcing + emission to frameworkless bootstrap/host utilities.

Files:
- `src/lib/App.php`
- `examples/frameworkless/index.php`
- any index/bootstrap entry files

Acceptance:
- core can be instantiated without SAPI components
- frameworkless example still works

## Slice 8: Replace static token state with scoped provider (High)

Changes:
1. Introduce `ReentrancyTokenContext` service.
2. Middleware writes token into context; client reads from context.
3. Remove `ActorToken::$token` static mutable state.

Files:
- `src/lib/Middleware/Defaults/ActorToken.php`
- `src/lib/Client/DaprHttpClient.php`
- DI wiring in `src/config.php`
- related tests

Acceptance:
- no static mutable token state
- behavior parity for actor reentrancy headers

## Slice 9: Configuration validation layer (High)

Changes:
1. Add VO validation (constructor guards/factories).
2. Validate class-string entries (`cacheClass`, middleware instances, etc.).
3. Fail fast with explicit exceptions.

Files:
- config VO classes
- `src/config.php` factories
- tests for invalid config cases

Acceptance:
- malformed config fails at build time with clear messages

## Slice 10: Workflow package structure cleanup (Medium)

Changes:
1. Move generated gRPC/proto classes to dedicated generated subtree.
2. Keep handwritten runtime executor/context/registry in a clean core runtime subtree.
3. Update namespaces/imports and generation scripts.

Files:
- `src/lib/Workflow/Runtime/*`
- `proto/*` generation tooling scripts

Acceptance:
- clear separation of generated vs handwritten code
- generation process reproducible and documented

## Slice 11: Hosting composition guidance for app + workflow worker (Medium)

Changes:
1. Provide frameworkless host patterns for:
   - HTTP-only
   - worker-only
   - coordinated host strategy
2. Keep this as host-level composition, not core coupling.

Files:
- `examples/frameworkless/*`
- `examples/workflow-worker/*`

Acceptance:
- clear operator/developer guidance for running both systems

## Slice 12: Cleanup and deprecation pass (Medium)

Changes:
1. Normalize naming inconsistencies in route handler internals.
2. Audit/remove dead compatibility aliases not needed.
3. Update readme/migration docs to reflect library-first and workflow support.

Files:
- `src/lib/App.php`
- docs/readme/examples

Acceptance:
- docs and examples match actual architecture

## 6. Test and Quality Gates

For every slice:
1. `php -l` on touched files
2. Focused phpunit suites
3. Full `phpunit` before merge of final slice
4. `mago lint`, `mago analyze`, `mago fmt --check` (or equivalent CI enforcement)
5. Rector dry-run only for targeted modernization tasks

Additional mandatory gates:
- Add gRPC integration tests before final merge of workflow-related structural changes.
- Stabilize or quarantine flaky test with explicit reason.

## 7. Ownership Model

- Architecture owner: validates boundary decisions per slice.
- Runtime/hosting owner: frameworkless host and lifecycle concerns.
- Workflow owner: determinism and gRPC compatibility.
- QA owner: test gate enforcement and flaky test policy.

## 8. Deliverables Checklist

- [ ] Slice 6 merged
- [ ] Slice 7 merged
- [ ] Slice 8 merged
- [ ] Slice 9 merged
- [ ] Slice 10 merged
- [ ] Slice 11 merged
- [ ] Slice 12 merged
- [ ] Readme and migration notes updated
- [ ] ADR links updated if decisions evolve

## 9. Notes for Engineers

- Keep cohesive behavior together: do not over-fragment classes unless logic is reused or clearly separate.
- Avoid introducing interfaces without real extension requirements.
- Prefer concrete services + explicit constructor dependencies.
- Preserve API compatibility unless an approved breaking change is scheduled.
