---
status: todo
depends_on: []
---

# 022/02 — Inline `BulkEntry` and `TopicPayloads` into `TopicCallbacks`

Spec: [022 AppCallback & Bridge Route Translation](../spec.md) (Criterion **C2**).

## Outcome

Eliminate two single-caller `@internal` files (`BulkEntry.php` and `TopicPayloads.php`) by moving bulk entry validation and `rawPayload` decoding directly into `TopicCallbacks`, keeping all pub/sub wire rules in one file.

## Completion Boundary

- Move bulk envelope entry validation (`entryId`/`metadata`) from `src/AppCallback/BulkEntry.php` and raw-payload base64 / synthetic `CloudEvent` decoding from `src/AppCallback/TopicPayloads.php` into `src/AppCallback/TopicCallbacks.php`.
- Delete `src/AppCallback/BulkEntry.php` and `src/AppCallback/TopicPayloads.php`.

## Contracts to Preserve

- Single and bulk pub/sub delivery, Go-boolean `rawPayload` handling, base64 decoding for raw bulk entries, per-entry `entryId` status responses, and `RETRY` fallback on handler exceptions.
- `tests/PubSubCallbackTest.php` passes without weakening assertions.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/PubSubCallbackTest.php tests/DaprAppHandlerTest.php && composer analyze && composer lint
```
