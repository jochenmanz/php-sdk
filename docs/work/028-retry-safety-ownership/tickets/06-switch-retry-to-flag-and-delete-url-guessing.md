---
status: todo
depends_on: [028/03, 028/04, 028/05]
---

# 028/06 — Switch `IdempotentRetry` to `dapr_repeatable` and delete URL guessing

Spec: [028 Retry Safety Ownership](../spec.md).

## Outcome

Make `IdempotentRetry` retry only when `IdempotentRetry::OPTION` (`dapr_repeatable`) is `true` (plus budget, `ConnectException`/`503`, and replayable body), deleting the HTTP method list, 3 hardcoded URL prefixes, and `CONFIGURATION_SUBSCRIPTION` regex.

## Completion Boundary

- In `src/Client/Internal/IdempotentRetry.php`:
  - Wrap the Guzzle middleware callable so per-request `$options` are captured in scope (Guzzle 8's `RetryMiddleware` decider receives only `($retries, $request, $response, $exception)`, not `$options`), evaluate `($options[self::OPTION] ?? false) === true` (so a missing option evaluates to `false` with no undefined-array-key warning), and delete the method list, URL prefix list, and `CONFIGURATION_SUBSCRIPTION` regex.
- In `tests/DaprHttpClientTest.php`:
  - Update `testRetriesRepeatOnlyCallsThatAreSafeToRepeat()` (`:131`) so a raw state `GET` expects 1 attempt (never retried), keeping positive retry coverage through an opted-in SDK handler (for both `503` and `ConnectException`), and rewrite `effectfulCalls` to verify raw Guzzle requests on `DaprHttpClient` are never retried.
- Update docblocks in `DaprHttpClient.php` and `DaprClient.php`, and add a `CHANGELOG.md` entry.
- Verify `tests/RetrySafetyTest.php` stays completely green (covering both `503` and `ConnectException` paths).

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/RetrySafetyTest.php tests/DaprHttpClientTest.php tests/ConfigurationHandlerTest.php && composer analyze && composer lint && composer test
```
