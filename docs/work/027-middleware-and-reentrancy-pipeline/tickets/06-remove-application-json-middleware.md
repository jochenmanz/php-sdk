---
status: todo
depends_on: [027/02]
---

# 027/06 — Stop rewriting `Content-Type` via `ApplicationJson`

Spec: [027 Middleware & Reentrancy Pipeline](../spec.md).

## Outcome

Remove `src/Middleware/Defaults/Response/ApplicationJson.php` so fallback and empty Dapr responses are not silently stamped with `Content-Type: application/json` (isolated in its own slice so it can be reverted independently if needed).

## Completion Boundary

- Delete `src/Middleware/Defaults/Response/ApplicationJson.php` and remove it from `HttpMiddlewareConfiguration::defaults()`.
- Update `tests/DaprAppHandlerTest.php` (line 378) and record the behavior change in `CHANGELOG.md`.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/DaprAppHandlerTest.php && composer analyze && composer lint
```
