---
status: todo
depends_on: [028/02]
---

# 028/04 — Declare `repeatable` on jobs, workflow, binary store, and crypto handlers

Spec: [028 Retry Safety Ownership](../spec.md).

## Outcome

Explicitly declare `'repeatable' => true` on safe operations in `JobsHandler`, `WorkflowHandler`, `BinaryStoreHandler` (`get`, `getStream`, `delete`, and `PUT` only when `overwrite: true`), and `CryptoHandler`, verified in `tests/RetrySafetyTest.php`.

## Completion Boundary

- Pass `'repeatable' => true` on safe calls in `JobsHandler`, `WorkflowHandler`, `BinaryStoreHandler`, and `CryptoHandler`.
- Add declaration assertions in `tests/RetrySafetyTest.php`.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/RetrySafetyTest.php tests/JobsHandlerTest.php tests/WorkflowTest.php tests/AlphaDataHandlersTest.php tests/CryptoHandlerTest.php && composer analyze && composer lint
```
