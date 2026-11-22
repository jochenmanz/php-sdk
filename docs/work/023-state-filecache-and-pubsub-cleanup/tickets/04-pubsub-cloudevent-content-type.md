---
status: todo
depends_on: []
---

# 023/04 — Move `CloudEvent` content-type ownership from `Topic` into `PubSubHandler`

Spec: [023 State, FileCache & PubSub Cleanup](../spec.md) (Criterion **C3**).

## Outcome

Give `PubSubHandler` single ownership of the `CloudEvent` → `application/cloudevents+json` wire rule so direct `$client->pubsub->publish()` and `publishBulk()` calls do not double-wrap `CloudEvent` payloads, and strip the duplicated check from `Topic::publish()`.

## Completion Boundary

- Update `PubSubHandler::publishAsync()` in `src/Client/Handlers/PubSubHandler.php` to send `Content-Type: application/cloudevents+json` when `$data instanceof CloudEvent`.
- Update `PubSubHandler::publishBulkAsync()` to default an entry's `contentType` to `application/cloudevents+json` when its event is a `CloudEvent` and no explicit `contentType` was supplied.
- Remove the duplicated `instanceof CloudEvent` branch from `Topic::publish()` in `src/PubSub/Topic.php`.
- Add direct `PubSubHandler::publish()` and `publishBulk()` `CloudEvent` wire tests in `tests/PublishTest.php`.

## Contracts to Preserve

- Explicit `contentType` for non-`CloudEvent` payloads (e.g., `application/octet-stream`), `CloudEvent` always sending `application/cloudevents+json`, and `Topic`'s existing constructor and `publish()` signature.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/PublishTest.php && composer analyze && composer lint
```
