---
status: todo
depends_on: []
---

# 026/02 — Decouple containerless unit tests from `DaprTests` php-di setup

Spec: [026 Test Seam Decoupling, DI Wiring & Minor Leanness](../spec.md) (Criterion **C2**).

## Outcome

Stop containerless unit tests from booting a full `php-di` container + Monolog definitions in `setUp()` by extracting a minimal containerless HTTP-mock test trait and migrating containerless workflow and handler tests onto `PHPUnit\Framework\TestCase`.

## Completion Boundary

- Move `tests/OrchestrationExecutorTest.php`, `tests/WorkflowRuntimeTest.php`, and `tests/RegistryTest.php` off `DaprTests` onto `PHPUnit\Framework\TestCase`.
- Extract a minimal containerless HTTP/transport mock trait under `tests/` (wrapping `MockHandler` + `GuzzleTransport`) and migrate the containerless Part-1 handler tests (`ActorHandlerPathTest`, `BindingHandlerTest`, `ConfigurationHandlerTest`, `HandlerResponseTypeTest`, `HealthTest`, `InvokeHandlerTest`, `LockHandlerTest`, `MetadataHandlerTest`, `SecretTest`, `StateTransactionBodyTest`, `WorkflowTest`) onto `TestCase` using it.
- Keep `tests/DaprTests.php` intact for tests that genuinely test `examples/config.php` php-di wiring.

## Contracts to Preserve

- Every existing test assertion and wire verification remains intact; zero test behavior is weakened.

## Verification

```bash
composer dump-autoload && composer test && composer analyze && composer lint
```
