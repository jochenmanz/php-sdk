---
status: todo
depends_on: []
---

# 023/05 — Keep `SubscriptionPhase::Closed` terminal and tighten `StreamingSubscription` seam

Spec: [023 State, FileCache & PubSub Cleanup](../spec.md) (Criterion **C4**).

## Outcome

Fix the double-cancellation bug in `StreamingSubscription::processNext()`, replace magic status integers `0/1/2` with generated `TopicEventResponseStatus` constants, move internal `SubscriptionPhase` into `Dapr\PubSub\Internal`, and switch `StreamingSubscriptionIntegrationTest` to the public `StreamingSubscription::connect()` seam.

## Completion Boundary

- Update `src/PubSub/StreamingSubscription.php`:
  - Ensure `SubscriptionPhase::Closed` is strictly terminal via a single close helper so `$stream->cancel()` runs at most once even on cancel-then-throw or read-error-after-cancel.
  - Replace magic ints `0, 1, 2` with `Dapr\Proto\Runtime\V1\TopicEventResponse\TopicEventResponseStatus::SUCCESS / RETRY / DROP`.
- Move `src/PubSub/SubscriptionPhase.php` to `src/PubSub/Internal/SubscriptionPhase.php` (updating its namespace and `StreamingSubscription`'s import).
- Add cancel-count assertions for cancel-then-throw and read-throw-after-cancel in `tests/StreamingSubscriptionTest.php`.
- Update `tests/integration/StreamingSubscriptionIntegrationTest.php` to use `StreamingSubscription::connect(..., timeout: ...)` instead of constructing `GrpcTopicEventStream` manually.

## Contracts to Preserve

- Public `StreamingSubscription::connect()`, `processNext()`, `cancel()`, `RETRY` ack on handler/decode exceptions, and `IllegalStateTransition` on re-entrant `processNext()`.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/StreamingSubscriptionTest.php && composer analyze && composer lint
```
