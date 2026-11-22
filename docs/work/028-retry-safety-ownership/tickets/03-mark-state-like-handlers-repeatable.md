---
status: todo
depends_on: [028/02]
---

# 028/03 — Declare `repeatable` on state, secrets, configuration, metadata, and sidecar handlers

Spec: [028 Retry Safety Ownership](../spec.md).

## Outcome

Explicitly declare `'repeatable' => true` on safe operations in `StateHandler`, `SecretsHandler`, `ConfigurationHandler` (`get` only), `MetadataHandler`, and `SidecarHandler`, verified through a recording `SidecarTransport` in `tests/RetrySafetyTest.php`.

## Completion Boundary

- Pass `'repeatable' => true` on safe calls in `StateHandler`, `SecretsHandler`, `ConfigurationHandler` (`get` only — never subscribe/register/unsubscribe), `MetadataHandler`, and `SidecarHandler`.
- Add declaration assertions in `tests/RetrySafetyTest.php`.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/RetrySafetyTest.php tests/StateTest.php tests/SecretTest.php tests/ConfigurationHandlerTest.php tests/MetadataHandlerTest.php tests/HealthTest.php && composer analyze && composer lint
```
