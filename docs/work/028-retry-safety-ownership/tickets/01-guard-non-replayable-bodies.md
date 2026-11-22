---
status: todo
depends_on: []
---

# 028/01 — Guard non-replayable bodies in `IdempotentRetry`

Spec: [028 Retry Safety Ownership](../spec.md).

## Outcome

Fix the live silent-overwrite bug on streaming `PUT` retries (`BinaryStoreHandler::set(overwrite: true)`, `CryptoHandler::encryptStream`/`decryptStream`) by refusing to retry any request whose body is neither empty (`getSize() === 0`) nor seekable (`isSeekable()`).

## Completion Boundary

- In `src/Client/Internal/IdempotentRetry.php`: require `$body->getSize() === 0 || $body->isSeekable()` before retrying.
- In `tests/DaprHttpClientTest.php`: add a seam test through `BinaryStoreHandler::set(overwrite: true)` with a fake sidecar that rewinds seekable bodies, reads the body, and answers `503` then `204`:
  - `NoSeekStream`: assert 1 attempt and `DaprException(503)` (red on `77ee369`).
  - Seekable stream: assert 2 attempts, both receiving `"payload"`.
- Update the retries row in `docs/client.md`.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/DaprHttpClientTest.php tests/AlphaDataHandlersTest.php && composer analyze && composer lint
```
