---
status: todo
depends_on: []
---

# 025/05 — Extract private path helpers in `SearchHandler` and `VectorHandler` and update `DaprClient` docblock

Spec: [025 Bridge Hardening, Config Unification & Handler Polish](../spec.md) (Criterion **C4**).

## Outcome

Remove 15 repeated inline URL-encoding path concatenations in `SearchHandler` and `VectorHandler` using small private path helpers (matching `ActorHandler::actorPath()` and `BinaryStoreHandler::path()`), and update `DaprClient`'s class docblock to list `binaryStore`, `search`, and `vector`.

## Completion Boundary

- Extract small private path helpers in `src/Client/Handlers/SearchHandler.php` and `src/Client/Handlers/VectorHandler.php`.
- Update `src/Client/DaprClient.php`'s class docblock to include `binaryStore`, `search`, and `vector`.

## Contracts to Preserve

- Exact wire request URIs and URL-encoding for all Search and Vector operations (independent of `028/05`'s retry declarations).

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/AlphaDataHandlersTest.php tests/DaprClientTest.php && composer analyze && composer lint
```
