---
status: todo
depends_on: [027/02]
---

# 027/04 — Move trace header echo into `DaprAppHandler` and delete `Tracing`

Spec: [027 Middleware & Reentrancy Pipeline](../spec.md) (Finding **F2**).

## Outcome

Read `traceparent`/`tracestate` directly from request headers in `DaprAppHandler` and delete the split-brain `src/Middleware/Defaults/Tracing.php` class.

## Completion Boundary

- Update `DaprAppHandler::propagateTraceHeaders()` to read `traceparent` and `tracestate` directly from request headers (removing `Tracing::TRACE_*_KEY` attribute reads).
- Delete `src/Middleware/Defaults/Tracing.php`, remove it from `HttpMiddlewareConfiguration::defaults()`, and update `tests/HttpMiddlewareConfigurationTest.php`.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/DaprAppHandlerTest.php tests/HttpMiddlewareConfigurationTest.php && composer analyze && composer lint
```
