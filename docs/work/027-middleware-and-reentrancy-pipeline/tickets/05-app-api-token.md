---
status: todo
depends_on: [027/02]
---

# 027/05 — Replace `TokenAuth` with `AppApiToken` and answer `401` directly

Spec: [027 Middleware & Reentrancy Pipeline](../spec.md).

## Outcome

Replace `Dapr\Middleware\Defaults\TokenAuth` with a focused public `Dapr\AppCallback\AppApiToken` (`accepts(RequestInterface): bool`) used directly by `DaprAppHandler::handle()` (answering `401` without throwing) and custom routes.

## Completion Boundary

- Add `src/AppCallback/AppApiToken.php` (`accepts(RequestInterface): bool`, reading `APP_API_TOKEN` with constant-time compare).
- Call `AppApiToken::accepts()` directly in `DaprAppHandler::handle()`, answering `401` directly on failure.
- Delete `src/Middleware/Defaults/TokenAuth.php` (and `src/Exceptions/Http/Unauthorized.php` if zero callers remain).
- Update `docs/hosting.md` (`TokenAuth` examples) and `tests/Fixtures/LaravelConfigurationController.php`.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/DaprAppHandlerTest.php tests/LaravelProviderTest.php tests/LaravelRoutesTest.php && composer analyze && composer lint
```
