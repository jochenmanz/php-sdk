---
status: agreed
priority: 8
depends_on: []
---

# Retry Safety Ownership (Audit Tier 3-2)

**Source:** Opus `architect` Design assessment at revision `77ee369` (`2.0.0 (unreleased)`).

- [028/01 Guard non-replayable bodies in IdempotentRetry](tickets/01-guard-non-replayable-bodies.md)
- [028/02 Carry repeatable option through SidecarTransport and add RetrySafetyTest characterization table](tickets/02-repeatable-option-and-characterization-table.md)
- [028/03 Declare repeatable on state, secrets, configuration, metadata, and sidecar handlers](tickets/03-mark-state-like-handlers-repeatable.md)
- [028/04 Declare repeatable on jobs, workflow, binary store, and crypto handlers](tickets/04-mark-jobs-workflow-binary-crypto-repeatable.md)
- [028/05 Declare repeatable on search and vector handlers](tickets/05-mark-search-vector-repeatable.md)
- [028/06 Switch IdempotentRetry to dapr_repeatable and delete URL guessing](tickets/06-switch-retry-to-flag-and-delete-url-guessing.md)
- [028/07 Update retry documentation and bridge config wording](tickets/07-update-retry-wording-and-docs.md)

## Agreed Design

**Chosen design (Design B — Handler declares `repeatable`, middleware runs retry):**
- `SidecarTransport::request()` gains optional `'repeatable' => bool`.
- Safe handler call sites explicitly pass `'repeatable' => true`; `GuzzleTransport` translates it to `IdempotentRetry::OPTION = 'dapr_repeatable'`.
- `IdempotentRetry` enforces four rules: retry budget, `ConnectException` or `503` trigger, replayable body (`getSize() === 0 || isSeekable()`), and exponential backoff. The HTTP method list, 3 hardcoded path prefixes, and `CONFIGURATION_SUBSCRIPTION` regex are deleted so unmarked calls default to **no retry**.

**Reproduced live bug (Guzzle 8.0.0):** `BinaryStoreHandler::set(overwrite: true)` with a non-seekable `StreamInterface` resends `""` on `503` and reports success, silently overwriting stored data with empty bytes (`CryptoHandler::encryptStream`/`decryptStream` hit the same path). Guzzle 8 rewinds seekable bodies to offset 0 on every send.

**Alternatives rejected:**
- *Design A (guard only):* Fixes the bug but keeps retry-by-default URL guessing.
- *Design C (retry loop inside `GuzzleTransport`):* Breaks public `DaprHttpClient` signatures and bridge wiring to reimplement Guzzle's backoff.

**Compatibility requirements (`2.0.0` unreleased):**
1. Raw Guzzle requests sent directly on a `DaprHttpClient` with `retries > 0` are no longer retried automatically.
2. Non-seekable request bodies are never retried (even on `ConnectException`, deliberately conservative).
