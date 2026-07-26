# Library-First Refactor Plan

## Goal
Move side-effecting runtime concerns (globals, SAPI emission, process error handlers) out of core SDK classes and keep the SDK as a reusable service library for:
- Symfony bundle integration
- Laravel package integration
- Frameworkless examples/e2e bootstrap

## Architectural Target
- Core (`src/lib`) contains container-agnostic, side-effect-light services.
- Configuration is represented by typed value objects instead of string-key container contracts.
- Framework integrations own bootstrapping, request source, and response emission.
- Frameworkless examples provide a minimal bootstrap reference for e2e tests.

## Slices

### Slice 1 (High-value, low-risk): Typed actor runtime configuration
Scope:
- Introduce `ActorRuntimeConfiguration` value object.
- Wire `src/config.php` to construct and use the value object.
- Refactor actor cache class resolution in `ActorRuntime` to use the typed config object.
- Keep `ActorConfig` public constructor API stable for now.

Outcomes:
- Removes first critical string-key config hotspot from runtime path.
- Reduces naming/parameter drift risk between config keys and constructors.

Validation:
- `tests/ActorConfigTest.php`
- `tests/ActorTest.php`

### Slice 2: Expand typed configuration contract
Scope:
- Introduce typed config objects for HTTP middleware lists, pubsub defaults/subscriptions, and app runtime toggles.
- Keep backwards-compatible string-key aliases in `src/config.php` during migration.

Outcomes:
- A framework package can map native config directly into typed SDK config services.

### Slice 3: Remove runtime side effects from core `App`
Scope:
- Remove process-global side effects from `App::create()` (`error_reporting`, `ini_set`, global error handler, hard exit).
- Keep `App` focused on request->response orchestration.

Outcomes:
- Core becomes framework-neutral and safer to compose in host runtimes.

### Slice 4: Frameworkless bootstrap reference
Scope:
- Add minimal frameworkless bootstrap implementation in examples for e2e and local reference.
- Bootstrap owns globals/SAPI emission and container wiring.

Outcomes:
- Clear separation: examples are runtime host; SDK remains library.

### Slice 5: Framework package integration seams
Scope:
- Define service registration contracts and extension points for Symfony/Laravel packages.
- Ensure no static app bootstrap assumption remains in SDK core.

Outcomes:
- Symfony bundle and Laravel package can instantiate services via native DI lifecycles.

## Review Gate
After each slice:
- Run focused test suites relevant to touched areas.
- Keep changes additive/compatible where practical.
- Stop for review before next slice.
