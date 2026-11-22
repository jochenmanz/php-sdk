---
status: todo
depends_on: [028/06]
---

# 028/07 — Update retry documentation and bridge config wording

Spec: [028 Retry Safety Ownership](../spec.md).

## Outcome

Align retry wording in `AGENTS.md`, Symfony `Configuration.php`, and Laravel `dapr.php` with the explicit `repeatable` transport contract.

## Completion Boundary

- Update the transport-options note in `AGENTS.md`.
- Update the `retries` info string in `src/Bridge/Symfony/DependencyInjection/Configuration.php` and the comment in `src/Bridge/Laravel/Resources/config/dapr.php`.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/SymfonyBundleTest.php tests/LaravelProviderTest.php && composer analyze && composer lint
```
