---
status: todo
depends_on: [029/01]
---

# 029/06 — Unify `clearRetired` helper in `ActorRuntime` and resolve `inboundActivationKey`

Spec: [029 KeyLedger & ActorRuntime Tightening](../spec.md).

## Outcome

Collapse `ActorRuntime::runClear()` and `runClearAfterFailedActivation()` into a single `clearRetired(ClearTicket): ?\Throwable` helper (removing both boolean flags and one `@mago-expect`), and remove `inboundActivationKey()` by folding its `JsonException` into `resolveActor()`.

## Completion Boundary

- Replace `runClear()` and `runClearAfterFailedActivation()` in `src/Actors/ActorRuntime.php` with `clearRetired(ClearTicket): ?\Throwable`, returning the clear error from `runSettle()` and throwing it only in `leaveReturnedTurn()`.
- Remove `inboundActivationKey()`, catch `\JsonException` alongside `NotFound` in `resolveActor()`, normalize `\JsonException` to `NotFound` (matching `notLocated()`) before `CallbackLoan::notFound()` attribution and rethrow, and verify the invalid-UTF-8 (`%FF`) `404 ERR_ACTOR_NOT_FOUND` path.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/HostedActorIdentityTest.php tests/ActorLifecycleTest.php tests/ActorScheduleHarnessTest.php && composer analyze && composer lint
```
