---
status: todo
depends_on: [028/02]
---

# 028/05 — Declare `repeatable` on search and vector handlers

Spec: [028 Retry Safety Ownership](../spec.md).

## Outcome

Explicitly declare `'repeatable' => true` on safe `GET`/`DELETE` operations in `SearchHandler` and `VectorHandler`, verified in `tests/RetrySafetyTest.php`.

## Completion Boundary

- Pass `'repeatable' => true` on safe calls in `src/Client/Handlers/SearchHandler.php` and `src/Client/Handlers/VectorHandler.php`.
- Add declaration assertions in `tests/RetrySafetyTest.php`.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/RetrySafetyTest.php tests/AlphaDataHandlersTest.php && composer analyze && composer lint
```
