---
status: todo
depends_on: [027/07]
---

# 027/08 — Inline remaining `SharedTokenContext` check into `DaprAppBuilder`

Spec: [027 Middleware & Reentrancy Pipeline](../spec.md) (Finding **F3**).

## Outcome

Delete `src/AppCallback/SharedTokenContext.php` by inlining its single remaining builder check directly into `DaprAppBuilder::build()`.

## Completion Boundary

- Inline the replacement-client reentrancy-context check from `src/AppCallback/SharedTokenContext.php` into `src/AppCallback/DaprAppBuilder.php` and delete `SharedTokenContext.php`.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/DaprAppHandlerTest.php && composer analyze && composer lint
```
