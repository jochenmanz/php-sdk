# ADR 0002: Keep PSR-7 Transport Boundary for Now

- Status: Accepted
- Date: 2026-07-24
- Deciders: SDK maintainers
- Related: adr/0001-library-first-core-and-bootstrap-boundary.md

## Context

As part of the library-first refactor, we evaluated whether PSR-7 should be removed from the SDK core.

Current state:
- The SDK request/response flow is built around PSR-7 and PSR-15 contracts.
- Planned integrations include Symfony and Laravel, each with their own native HTTP abstractions and DI lifecycle.
- A frameworkless reference implementation is required for examples and e2e tests.

Question:
- Should we remove PSR-7 now and introduce custom contracts or a larger HTTP abstraction rewrite?

## Decision

We will keep PSR-7/PSR-15 as the transport boundary for now.

This decision is intentionally time-scoped to the current migration phase. We will re-evaluate only after the library-first slices are complete and integration friction is measured.

## Rationale

1. Interoperability
- PSR-7 provides a stable, ecosystem-standard contract between the SDK and host runtimes.
- It keeps Symfony/Laravel/frameworkless adapters simpler and consistent.

2. Migration focus
- The current high-value work is side-effect separation and typed configuration.
- A PSR-7 removal now would broaden scope and increase delivery risk.

3. Cost vs. value
- Replacing PSR-7 requires designing and maintaining custom transport contracts and adapters.
- This would likely increase maintenance burden without clear near-term benefit.

4. Testability and tooling
- Existing tests, middleware flows, and interop tooling already align with PSR-7/PSR-15.
- Keeping PSR-7 avoids unnecessary churn during architectural stabilization.

## Alternatives considered

### A) Remove PSR-7 now and introduce custom request/response contracts
Rejected for now:
- High migration cost and breaking surface.
- New abstraction maintenance burden.
- Distracts from current library-first milestones.

### B) Keep PSR-7 only at the edge while making internals more transport-agnostic (chosen)
Accepted:
- Preserves interoperability.
- Allows gradual refactoring of domain/services independent of HTTP details.

## Consequences

### Positive

- Reduces migration risk and scope during active refactor.
- Keeps framework integration paths straightforward.
- Maintains compatibility with current middleware and test setup.

### Trade-offs

- PSR-7 remains a visible dependency in the SDK transport flow.
- Full transport abstraction (if ever needed) is deferred.

## Review trigger

Re-evaluate this ADR after:
1. Library-first slices are completed.
2. Symfony/Laravel integration prototypes are in place.
3. Concrete evidence shows PSR-7 is a blocker (performance, complexity, or integration friction).

Until these triggers are met, PSR-7 remains the default transport boundary.
