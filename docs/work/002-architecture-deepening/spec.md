# Deepen gRPC response completion

Authorized 2026-11-18 on `feat/close-sdk-capability-gaps`, base `a05acfd`.
Apply Matt Pocock's architecture skill pinned at `5863806dd4e15c63174bee4e7515a4256792ecfa`.

The connection currently owns both native dispatch and response completion. Facade tests substitute the entire
RPC invoker, so they cannot catch mistakes in real promise completion, status precedence, or cancellation.
Concentrate completion in an internal module whose interface returns the same typed promise callers use.
Keep native `UnaryCall` as the external dependency; its test adapter requires no native extension.

The deletion test favors retaining the typed result DTOs, `RpcInvoker`, and framework registrations: deleting
them would move protocol knowledge to callers or weaken explicit constructor typing. A new registry or a shared
HTTP/gRPC protocol model is outside scope. The workflow worker has different streaming/reconnect ownership;
consolidating it here would expand the change without evidence of compatible lifecycles.

Completion criteria:

- [x] Native dispatch delegates response/status/cancellation interpretation to one internal module.
- [x] Tests cross its promise interface and cover success, status precedence and binary trailers, missing response,
  native failures, SDK exception identity, and cancellation without waiting.
- [x] Preserve public methods, optional dependency checks, deadlines, auth, and stream behavior.
- [x] Full suite, Mago checks, and affected native gRPC integration pass; disclose runtime limits.
- [x] Commit locally and deliver the visual before/after report. Independent review belongs to the coordinator.

Verification: 1,195 tests / 4,613 assertions without ext-grpc; 1,195 tests / 4,605 assertions with ext-grpc,
with four conditional dependency tests skipped (covered without the extension). Both full runs report 27 PHPUnit
notices outside the new focused suite. The six new focused tests pass with 14 assertions and no notices.
Mago lint, analysis and formatting checks pass. Four native Dapr 1.19.0 gRPC integrations pass with 12 assertions
and no skips: state/publish, SDK errors, deadline and token authentication. Disposable sidecars and Redis stopped.
TLS, Docker and the entire workflow/alpha/stream integration suite were not rerun for this response-only extraction;
their prior evidence is recorded in work item 001. No generated files, public methods or guides changed.

The improvement is testability and locality, not a runtime bug fix or an increase in building-block coverage.
Deleting `RpcResponse` would put completion knowledge back in the native connection and require native construction
to exercise these failures. The internal seam accepts the existing third-party `UnaryCall` adapter; no new transport
interface, registry, or application-facing dependency was introduced. Its six behavior tests protect the promise
contract rather than native channel construction. The older direct rich-status test was replaced by a promise test
that also proves a failed status takes precedence over an absent response.

Remaining recommendations, in priority order: verify remote TLS for both runtime and workflow connections before
attempting to share their channel setup (the workflow worker has a localhost name override and different reconnect
ownership); add framework-level operation coverage when registration drift actually occurs. Current registrations
include all handlers. Further gRPC shortcuts need concrete caller demand; the existing raw typed interface remains
available. These are follow-ups, not confirmed missing building blocks or reasons to broaden this refactor.
