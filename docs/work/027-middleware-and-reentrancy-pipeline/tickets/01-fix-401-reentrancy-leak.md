---
status: todo
depends_on: []
---

# 027/01 — Pin and fix the `401` `Dapr-Reentrancy-Id` leak

Spec: [027 Middleware & Reentrancy Pipeline](../spec.md) (Finding **F4**).

## Outcome

Fix the live security/protocol leak where a stale token in `ReentrancyTokenContext` is echoed as `Dapr-Reentrancy-Id` on a `401` response, and pin both the leak and cross-fiber isolation at the `DaprAppHandler::handle()` seam.

## Completion Boundary

- In `src/AppCallback/DaprAppHandler.php`: clear the reentrancy token context before running request middleware in `handle()`.
- In `tests/DaprAppHandlerTest.php`:
  - Add regression test: stale outer token + rejected request → `401` without `Dapr-Reentrancy-Id`, while `traceparent` is still echoed.
  - Add fiber-isolation test: Fiber A accepted with ID `X` suspends in a fallback; Fiber B is rejected and gets no `Dapr-Reentrancy-Id`; Fiber A resumes and still sees `X`.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/DaprAppHandlerTest.php && composer analyze && composer lint
```
