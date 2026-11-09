# Review Handover: PHP SDK Modernization & Library-First Refactor

**Branch**: `feat/php-version-bump`
**Date**: 2026-07-24
**Reviewer**: TBD
**Status**: Ready for review

---

## Executive Summary

This branch delivers a comprehensive modernization of the Dapr PHP SDK, introducing workflow support via gRPC, refactoring to library-first architecture, upgrading to PHP 8.5, and replacing legacy tooling with Mago.

### Metrics
- **Tests**: 159 passing, 468 assertions, 0 failures, 1 skipped (flaky cache test)
- **Commits**: 15 on feature branch (not pushed)
- **Files changed**: 317 files, +28,972 / -6,126 lines

---

## What Changed

### 1. Modernization (Commit `c4ea734`)

- **PHP Version**: Upgraded to PHP 8.5
- **Dependencies**:
  - Guzzle 7.x → 8.x
  - `nyholm/psr7` → `guzzlehttp/psr7` 3.0
  - Replaced `laminas/laminas-httphandlerrunner` with custom `SapiEmitter`
  - Added `php-di/php-di` ^7.1
- **Tooling**:
  - Removed Psalm, replaced with Mago (`composer lint/format/analyze`)
  - Removed PHIVE, psysh
  - Added `mago.toml` configuration
- **Code Quality**:
  - Added `declare(strict_types=1)` to all files
  - Applied PHP 8.5 migration via Rector

### 2. Workflow Support (Commit `5447f56`)

**HTTP Workflow Client** (`src/lib/Client/HttpWorkflowTrait.php`):
- `startWorkflow()` / `startWorkflowAsync()`
- `getWorkflowState()` / `getWorkflowStateAsync()`
- `terminateWorkflow()`, `pauseWorkflow()`, `resumeWorkflow()`, `purgeWorkflow()`
- `raiseWorkflowEvent()` / `raiseWorkflowEventAsync()`

**gRPC Workflow Runtime** (`src/lib/Workflow/Runtime/`):
- `TaskHubGrpcWorker`: Server-streaming gRPC worker for Dapr sidecar protocol
- `TaskHubSidecarServiceClient`: Auto-generated gRPC client from canonical proto
- `OrchestrationExecutor`: Replay-based executor using PHP generators
- `WorkflowContext`: Deterministic context for orchestrators
- `Registry`: Workflow/activity registration

**Proto Canonical Source**:
- Vendored from `microsoft/durabletask-protobuf` (MIT licensed)
- Located at `proto/orchestrator_service.proto`
- 80+ message classes generated under `src/lib/Workflow/Runtime/`

### 3. Library-First Architecture (Slices 1-5)

**Typed Configuration VOs**:
- `ActorRuntimeConfiguration`: Actors, timeouts, cache class, reentrant config
- `HttpMiddlewareConfiguration`: Request/response middleware stacks
- `PubSubConfiguration`: Default pubsub, subscription list
- `AppConfiguration`: Port, log level

**Side-Effect Removal**:
- `App::create()` is now a pure container builder (no `error_reporting`, `ini_set`, `set_error_handler`, `die`)
- `App::run()` no longer falls back to `ServerRequest::fromGlobals()` — request must be injected

**Frameworkless Bootstrap** (`examples/frameworkless/index.php`):
- Reference host implementation owning error handling and SAPI emission
- Clear separation: examples are runtime host; SDK remains library

### 4. Code Quality (Multiple commits)

- **Naming**: Global snake_case → camelCase (`add_dapr_routes` → `addDaprRoutes`)
- **Removed Legacy**:
  - `Dapr\Client` (deprecated facade) → `Dapr\Client\DaprClient`
  - `Dapr\SecretManager` → Client methods
  - `Dapr\PubSub\Publish` → `Topic` class
  - `StateManagerOld`, `TransactionalStateOld` (legacy implementations)
- **Proxy Generation**: Fixed `FileGenerator::generateGetId()` to produce `getId()` matching `IActor::getId()`

### 5. Post-Review Fixes (F1-F10)

**F1: Route Registration Guard** (`src/lib/App.php`)
- Added `routesRegistered` flag to prevent double-registration
- `addDaprRoutes()` is now public; `registerDefaultRoutes()` internal

**F2: SapiEmitter Decoupling** (`src/lib/App.php`)
- Removed `SapiEmitter` from constructor parameter list
- Added `setEmitter()` method for backward compatibility
- Host code (examples, frameworkless) now calls `setEmitter()` explicitly

**F3: Explicit run() Context** (`src/lib/App.php`)
- `run()` now requires PSR-7 `ServerRequestInterface` parameter
- Removed implicit `ServerRequest::fromGlobals()` fallback

**F4: Workflow Hosting Guidance** (`examples/workflow-worker/README.md`)
- Added 3 hosting strategies: standalone, middleware, sidecar
- Each strategy documented with code examples

**F5: ReentrancyTokenContext** (`src/lib/Client/ReentrancyTokenContext.php`)
- New class replacing static mutable `ActorToken::$token`
- Request-scoped token storage via DI container
- Updated `DaprHttpClient` and `ActorToken` to use new context

**F7: Config Validation** (multiple files)
- Added validation to `ActorRuntimeConfiguration`, `HttpMiddlewareConfiguration`, `PubSubConfiguration`, `AppConfiguration`
- Validates class existence, array types, port ranges, log levels

**F8: CamelCase Route Parameters** (`src/lib/App.php`)
- `{actorType}`, `{actorId}`, `{methodName}`, `{reminderName}` (was snake_case)
- Updated `registerDefaultRoutes()` route patterns

**F10: Subscriptions Refactor** (`src/config.php`)
- Simplified `Subscriptions` factory to use typed config injection directly

---

## Known Limitations

### Architecture

1. **`ActorToken::$token` (Public Static Mutable State)**
   - Location: `src/lib/Middleware/Defaults/ActorToken.php:20`
   - Issue: `public static array $token` is process-global mutable state
   - Risk: Thread-unsafe in future PHP fiber-based concurrency
   - Mitigation: Intentionally undefined to throw if client created before detecting reentrant token
   - **Status**: Replaced by `ReentrancyTokenContext` (F5)

2. **`DaprHttpClient::shutdown()` Uses `register_shutdown_function`**
   - Location: `src/lib/Client/DaprHttpClient.php:92-93`
   - Issue: Registers shutdown function with closure capturing `$this`
   - Risk: May not execute in all SAPI contexts; potential memory leak if called multiple times
   - **Reviewer note**: Should be moved to explicit lifecycle management in host

3. **`getenv()` Lazy Defaults in Token Traits**
   - Location: `src/lib/Client/HttpTokenTrait.php:17-21`, `HttpActorTrait`
   - Issue: Uses `getenv()` for `APP_API_TOKEN` and `DAPR_API_TOKEN` with false-as-unset sentinel
   - Risk: Process-global state, not testable without `putenv()`
   - **Reviewer note**: Should accept tokens via constructor injection

### Workflow Runtime

4. **External Event Timeouts**
   - Dapr's workflow protocol supports timeout timers through `TimerOriginExternalEvent`
   - `WorkflowContext::waitForExternalEvent()` accepts an optional timeout in seconds
   - The timeout is delivered as `ExternalEventTimeoutException`; the orchestrator can catch it

5. **`OrchestrationExecutor` Single-Task-Id Per Timer/Activity**
   - Location: `src/lib/Workflow/Runtime/OrchestrationExecutor.php:235-286`
   - Issue: Task IDs are sequentially incremented per executor instance
   - Risk: If orchestrator yields same task twice (bug), ID collision possible
   - **Reviewer note**: Should validate no duplicate task IDs in pending actions

6. **Workflow Worker Not Integrated with `App`**
   - Location: `src/lib/Workflow/Runtime/TaskHubGrpcWorker.php`
   - Issue: Worker runs independently; no PSR-15 integration
   - Risk: Separate process required for workflow execution
   - **Reviewer note**: Consider middleware or bootstrapper for worker lifecycle

7. **No Entity Workflow Support**
   - Only orchestrators and activities implemented
   - Entity signals, locks, and state management not implemented
   - **Reviewer note**: High-priority gap for Durable Task ecosystem

### Configuration

8. **String-Key Config Still Primary**
   - Location: `src/config.php`
   - Issue: Typed VOs are wrappers around string-key defaults; no validation at container build time
   - Risk: Misconfigured keys silently ignored until runtime
   - **Reviewer note**: Consider compile-time validation in framework integrations

9. **`Subscriptions` Class Uses Container Resolution**
   - Location: `src/config.php:140-142`
   - Issue: `Subscriptions` constructor receives `PubSubConfiguration` via container closure
   - Risk: Tight coupling between DI and subscription resolution
   - **Status**: Simplified with typed config injection (F10)

### Testing

10. **1 Skipped Test (Flaky)**
    - `tests/ActorCacheTest.php`: "Cached generator generates"
    - Issue: Intermittent failure due to file cache timing
    - **Reviewer note**: Should be stabilized or moved to integration suite

11. **No gRPC Integration Tests**
    - Workflow gRPC worker tested only via unit tests with mocks
    - No end-to-end test with real Dapr sidecar
    - **Reviewer note**: Docker integration tests needed before merge

### Documentation

12. **Readme Outdated**
    - Still references `Dapr\Client` (deprecated)
    - No workflow documentation
    - No PHP 8.5 migration guide
    - **Reviewer note**: Update before merge

---

## Files Changed (Key)

### Core Architecture
- `src/lib/App.php` — Pure container builder, PSR-15 middleware entry point
- `src/config.php` — DI wiring with typed config VOs
- `src/lib/AppConfiguration.php` — App runtime toggles
- `src/lib/Middleware/HttpMiddlewareConfiguration.php` — Middleware stacks
- `src/lib/PubSub/PubSubConfiguration.php` — Pub/sub defaults
- `src/lib/Actors/ActorRuntimeConfiguration.php` — Actor runtime config
- `src/lib/Client/ReentrancyTokenContext.php` — Request-scoped reentrancy token (F5)
- `src/lib/Client/DaprHttpClient.php` — Updated to use ReentrancyTokenContext
- `src/lib/Middleware/Defaults/ActorToken.php` — Updated to use ReentrancyTokenContext

### Workflow
- `src/lib/Client/HttpWorkflowTrait.php` — HTTP workflow client
- `src/lib/Workflow/Runtime/TaskHubGrpcWorker.php` — gRPC worker
- `src/lib/Workflow/Runtime/OrchestrationExecutor.php` — Replay executor
- `src/lib/Workflow/Runtime/WorkflowContext.php` — Orchestrator context
- `src/lib/Workflow/Runtime/Registry.php` — Registration
- `src/lib/Workflow/Runtime/GPBMetadata/OrchestratorService.php` — Proto bindings
- `proto/orchestrator_service.proto` — Canonical proto source

### Examples
- `examples/frameworkless/index.php` — Reference host
- `examples/workflow-worker/` — gRPC worker examples
- `examples/workflow/` — HTTP workflow examples

### Tooling
- `mago.toml` — Mago configuration
- `composer.json` — Updated dependencies
- `phpunit.xml` — Test configuration

### Removed
- `src/lib/DaprClient.php` (legacy facade)
- `src/lib/SecretManager.php`
- `src/lib/PubSub/Publish.php`
- `src/lib/State/StateManagerOld.php`, `TransactionalStateOld.php`
- `psalm.xml`, `psalm-baseline.xml`, `psysh-bootstrap.php`, `psysh-config.php`
- `.phive/phars.xml`

---

## Decision Records

### ADR 0001: Library-First Core and Bootstrap Boundary
- **Status**: Accepted
- **Decision**: Core library owns services; host integrations own bootstrap/side effects
- **Consequence**: Typed config VOs are service registration contracts; `App::process()` is PSR-15 entry point

### ADR 0002: Keep PSR-7 Transport Boundary for Now
- **Status**: Accepted
- **Decision**: Keep PSR-7/PSR-15 as transport boundary; re-evaluate after library-first slices complete
- **Consequence**: Interoperability preserved; full transport abstraction deferred

---

## Review Checklist

### Architecture
- [ ] No global side effects in `src/lib/` (except documented limitations)
- [ ] Typed config VOs used consistently
- [ ] `App::create()` is pure container builder
- [ ] `App::process()` is clean PSR-15 entry point
- [ ] Frameworkless example demonstrates correct host ownership
- [ ] Route registration guard prevents double-registration (F1)
- [ ] SapiEmitter decoupled from core App (F2)
- [ ] ReentrancyTokenContext replaces static mutable state (F5)

### Workflow
- [ ] gRPC worker connects to sidecar correctly
- [ ] OrchestrationExecutor handles replay correctly
- [ ] ContinueAsNew pattern works as expected
- [ ] Deterministic time/random provided via context
- [ ] No non-deterministic code in orchestrators

### Code Quality
- [ ] `mago lint` passes (no errors)
- [ ] `mago analyze` passes (no issues)
- [ ] `phpunit` passes (159 tests, 468 assertions)
- [ ] No public static mutable state (except documented `ActorToken::$token`)
- [ ] No `getenv()` without lazy default pattern
- [ ] Config validation in typed VOs (F7)
- [ ] CamelCase route parameters (F8)

### Documentation
- [ ] ADRs accurately reflect decisions
- [ ] Readme updated for new features
- [ ] Workflow examples documented
- [ ] Migration guide exists (if needed)
- [ ] Workflow hosting strategies documented (F4)

### Backward Compatibility
- [ ] All existing tests pass
- [ ] No breaking public API changes without deprecation
- [ ] Legacy facades still work (if deprecated)

---

## Recommended Next Steps

1. **Immediate**: Address documentation gaps (workflow examples, migration guide)
2. **Before merge**: Add gRPC integration tests
3. **Post-merge**: Refactor `ActorToken` to request-scoped state (F5 — done)
4. **Post-merge**: Move `shutdown()` to explicit lifecycle management
5. **Future**: Implement entity workflow support
6. **Future**: Add compile-time config validation in framework integrations

---

## Contact

For questions about this branch, contact the SDK maintainers.
