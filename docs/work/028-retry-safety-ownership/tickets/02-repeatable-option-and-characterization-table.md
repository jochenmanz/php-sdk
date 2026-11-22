---
status: todo
depends_on: [028/01]
---

# 028/02 — Carry `repeatable` option through `SidecarTransport` and add `RetrySafetyTest` characterization table

Spec: [028 Retry Safety Ownership](../spec.md).

## Outcome

Plumb the optional `repeatable?: bool` option from `SidecarTransport` through `GuzzleTransport` into `IdempotentRetry::OPTION` (with no behavior change yet), and add a full characterization table (`tests/RetrySafetyTest.php`) pinning every handler operation's retry count before switching `IdempotentRetry` in `028/06`.

## Completion Boundary

- Add `repeatable?: bool` to the options docblock on `src/Client/Transport/SidecarTransport.php`.
- Define `IdempotentRetry::OPTION = 'dapr_repeatable'` in `src/Client/Internal/IdempotentRetry.php`.
- Translate `'repeatable'` to `IdempotentRetry::OPTION` in `src/Client/Transport/GuzzleTransport.php` and verify it reaches the Guzzle handler stack in `tests/GuzzleTransportTest.php`.
- Add `tests/RetrySafetyTest.php` pinning every handler operation's attempt count under `retries: 1` with `[503, 2xx]` responses.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/GuzzleTransportTest.php tests/RetrySafetyTest.php && composer analyze && composer lint
```
