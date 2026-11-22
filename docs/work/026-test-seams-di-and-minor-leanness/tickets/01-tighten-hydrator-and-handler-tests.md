---
status: todo
depends_on: []
---

# 026/01 — Replace reflection mocks in `HydratorTest` and tighten weak handler/messenger assertions

Spec: [026 Test Seam Decoupling, DI Wiring & Minor Leanness](../spec.md) (Criterion **C1**).

## Outcome

Replace internal-coupled `Reflection*` mocks in `HydratorTest` and `DaprPubSubTransportFactoryTest` with real fixture/seam assertions, and close real coverage blind spots in `JobsHandlerTest` and `CryptoHandlerTest`.

## Completion Boundary

- In `tests/HydratorTest.php`: replace the 6 `createMock(\Reflection*...)` tests with real DTO fixture classes hydrated through `Hydrator`.
- In `tests/JobsHandlerTest.php`: replace `$this->assertTrue(true)` in `testScheduleJob` and `testDeleteJob` with real wire request assertions (method, URI, body).
- In `tests/CryptoHandlerTest.php`: add request URI and header (`dapr-key-name`, `dapr-data-encryption-cipher`) assertions to `testEncrypt`, `testEncryptWithCipher`, and `testDecrypt`.
- In `tests/DaprPubSubTransportFactoryTest.php`: replace private-property `ReflectionClass` inspections with observable transport behavior assertions.

## Contracts to Preserve

- Zero production code changes required; all assertions test public SDK contracts.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/HydratorTest.php tests/JobsHandlerTest.php tests/CryptoHandlerTest.php tests/DaprPubSubTransportFactoryTest.php && composer analyze && composer lint
```
