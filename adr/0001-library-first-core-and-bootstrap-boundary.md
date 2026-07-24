# ADR 0001: Library-First Core and Bootstrap Boundary

- Status: Accepted
- Date: 2026-07-24
- Deciders: SDK maintainers
- Related: LIBRARY_FIRST_IMPLEMENTATION_PLAN.md

## Context

The SDK currently mixes two responsibilities:

1. Core library responsibilities:
- Dapr domain APIs (actors, pubsub, state, workflow)
- request/response orchestration logic
- serialization/deserialization and middleware composition

2. Runtime/bootstrap responsibilities:
- reading global request state
- process-wide error handling
- SAPI response emission
- concrete DI bootstrap choices

This coupling makes framework integration harder:
- Symfony bundle integration expects Symfony DI to own object lifecycle and HTTP flow.
- Laravel package integration expects ServiceProvider/container conventions.
- Frameworkless examples and e2e need a minimal host, but that host should not define core architecture.

The current setup also increases fragility around string-keyed configuration and named parameter drift.

## Decision

We will make the SDK library-first and move runtime/bootstrap behavior to host integrations.

### Core principles

1. `src/lib` is framework-agnostic service code.
2. Core services use typed configuration value objects.
3. Frameworks own bootstrap and process-level side effects.
4. A frameworkless bootstrap exists only as a minimal reference host for examples and e2e tests.

### Scope boundaries

Core keeps:
- service classes and domain logic
- request-to-response behavior via pure service entry points
- typed configuration contracts

Host integrations (Symfony/Laravel/frameworkless) own:
- DI registration and environment mapping
- request source and response emission
- process-level error handling policy

## Alternatives considered

### A) Keep side effects in core and adapt frameworks around it
Rejected: conflicts with Symfony/Laravel lifecycle ownership and causes long-term integration friction.

### B) Introduce a generic runtime abstraction now
Rejected for now: adds an extra abstraction layer not required for Symfony/Laravel integration, where framework-native bootstrapping is preferred.

### C) Library-first core + framework-native bootstraps (chosen)
Accepted: aligns with Symfony bundle and Laravel package architecture while preserving frameworkless examples.

## Consequences

### Positive

- Clear ownership boundaries between SDK core and host runtime.
- Better compatibility with framework DI/container models.
- Lower risk of global-side-effect regressions in library code.
- Easier testing of core logic without SAPI/global dependencies.

### Trade-offs

- Requires incremental refactoring of configuration and bootstrap seams.
- Temporarily needs compatibility shims during migration.

## Implementation slices

The migration is executed in slices as defined in the implementation plan.

### Slice 1 (completed)
- Introduce `ActorRuntimeConfiguration`.
- Wire actor runtime and actor config through typed configuration.
- Keep public behavior stable.

### Slice 2 (completed)
- Introduce `HttpMiddlewareConfiguration`, `PubSubConfiguration`, `AppConfiguration`.
- Wire typed objects in `config.php` from string-key defaults.
- Inject `HttpMiddlewareConfiguration` into `App`, remove `container->get()` calls.
- Wire `Subscriptions` from `PubSubConfiguration`.

### Slice 3 (completed)
- Remove `error_reporting`, `ini_set`, `set_error_handler`, `die` from `App::create()`.
- `App::create()` is now a pure container builder.

### Slice 4 (completed)
- Add frameworkless bootstrap example in `examples/frameworkless/index.php`.
- Remove `ServerRequest::fromGlobals()` fallback from `App::run()`.

### Slice 5 (completed)
- Typed config objects (`ActorRuntimeConfiguration`, `HttpMiddlewareConfiguration`, `PubSubConfiguration`, `AppConfiguration`) are the service registration contracts.
- `App::process()` is the clean PSR-15 entry point for framework integrations.
- No static app bootstrap assumption remains in SDK core.

## Guardrails

1. Core library code must not require globals to function.
2. New side effects in `src/lib` require explicit review.
3. New config surfaces should be typed first, with compatibility aliases only where needed.
4. Each slice must include focused tests before moving to the next.
