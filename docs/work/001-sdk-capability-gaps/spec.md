# Close the SDK capability gaps

Agreed scope on 2026-11-18: implement all four capability gaps discussed after PR #10. Base: `cfbd7c9` on `main`. The user selected Sol for development and independent review and explicitly allowed parallel work.

## Outcomes

- General gRPC client support for the runtime's building-block operations, with a usable public API, shared endpoint/TLS/token configuration, typed results and SDK errors. Keep HTTP-only installations working without gRPC dependencies.
- Workflow history, instance listing and rerun through the workflow gRPC service, including typed public results and supported filters/pagination. Preserve the existing HTTP workflow API and accurately document upstream rerun limitations.
- Streaming pub/sub subscriptions for a PHP worker without an HTTP callback server, with explicit acknowledgement, cancellation, error handling and a usable lifecycle.
- Binary store, search and vector client operations supported by Dapr 1.19, including typed results, correct binary data handling, metadata and sync/async methods where applicable.

## Implementation constraints

Use the official Dapr 1.19 protocol/API contracts and reproducible pinned protobuf generation. Share gRPC connection/auth/deadline/error code across the features. Avoid routing gRPC through fabricated HTTP requests and responses. Preserve the public HTTP client, existing actor/workflow replay behavior and optional dependency boundaries.

Parallel authors own disjoint files and coordinate shared interfaces before integration. The coordinator owns integration, shared documentation and commits; authors must not stage or commit concurrently.

## Completion criteria

Each outcome has meaningful behavior coverage, including errors and lifecycle/partial-failure behavior. Add real-sidecar integration coverage and run it where the environment permits; report infrastructure or external-provider limitations explicitly. Run the full unit suite, Mago lint, static analysis and formatting checks on the integrated result. Update the support matrix, guides and public method mappings to match actual support. A fresh Sol reviewer must approve the final state after accepted repairs.

This request authorizes implementation and local commits. It does not request a new PR, publication or merge.

## Execution

- [x] General gRPC client and shared connection boundary.
- [x] Workflow history, listing and rerun.
- [x] Streaming pub/sub subscriptions.
- [x] Binary store, search and vector operations.
- [x] Integrated verification and documentation.
- [x] Independent Sol review and repair.

Verification before review: all 1,190 unit tests passed without ext-grpc (4,602 assertions). With ext-grpc loaded,
the suite passed with 4,594 assertions and four conditional dependency tests skipped; those ran in the no-extension
suite. All 38 integration tests passed with 178 assertions and no skips against native Dapr 1.19.0, Redis 8.0.2 and
Meilisearch 1.15.2, including a second token-protected sidecar. Mago lint, analysis, formatting, Composer validation,
shell syntax and component/compose YAML parsing passed. The Docker wrapper and TLS handshake were not exercised.

The first independent Sol review approved `b26066e` with no actionable findings and identified idle native signal
cancellation as unverified. A coordinator-run subprocess confirmed that an unbounded native gRPC read delays PHP
signal handlers. The public streaming factory now accepts an optional overall deadline; a real SIGTERM integration
test verifies cancellation of an idle stream within that explicit bound. The default stays unbounded. Documentation
explains the native limitation, deadline expiry and deliberate reconnection; a fresh review covers this follow-up.

The second independent Sol review approved the complete result through `25f38d8` with no must-fix, should-fix or
optional findings. Both reviews were read-only and assessed the coordinator-run evidence. All requested outcomes
are implemented and verified within the environment limits above; no publication or merge was performed.
