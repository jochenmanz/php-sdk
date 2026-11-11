# 02 Pub/sub discovery and delivery

Spec: the discovery, delivery and bulk rows of [B3](../spec.md#b3-dapr-app-callback-contract-dapr-119) and
[B4](../spec.md#b4-what-the-handler-does-for-each-callback), the topic parts of
[B5](../spec.md#b5-framework-neutral-registration), and [B12](../spec.md#b12-error-mapping-all-callbacks).

Depends on: 01.

## Outcome

An app registers topic subscriptions with or without a handler. `GET /dapr/subscribe` advertises them. Single and
bulk deliveries reach the per-event handler and get the status responses Dapr expects.

## Contracts

- `AppCallbacks::topic(Subscription $subscription, TopicHandler|Closure|string|null $handler = null)`. The builder
  exposes the same registration.
- `Dapr\AppCallback\TopicHandler`, `TopicEvent` and `DeliveryStatus` (string-backed enum: `SUCCESS`, `RETRY`, `DROP`).
- `Dapr\PubSub\Subscription` gains optional trailing parameters `metadata`, `deadLetterTopic` and `bulkSubscribe`.
  `route` becomes optional and defaults to `/dapr/pubsub/{pubsubname}/{topic}` with encoded segments.
  `Dapr\PubSub\BulkSubscribe` holds `enabled`, `maxMessagesCount` and `maxAwaitDurationMs`. Existing positional calls
  keep compiling.
- `PubSubConfiguration::$subscriptions` feeds the registry as declaration-only subscriptions.
- `Subscriptions` may stay as the discovery serialiser or be replaced. If it is replaced, delete it in ticket 05 and
  record it in the Upgrading list.

## Acceptance

- Discovery JSON matches the B3 shape. Optional keys (`metadata`, `deadLetterTopic`, `bulkSubscribe` and its
  optional fields) are omitted when unset. Declaration-only subscriptions are included. Their delivery path is not
  routed by the handler and falls through to the fallback.
- Single delivery:
  - `null`/void → `200 {"status":"SUCCESS"}`
  - an explicit `RETRY` or `DROP` comes back as returned
  - a throwing handler → `500` B12 body
  - an undecodable body → `200 {"status":"DROP"}` plus an error log
- `TopicEvent` carries the pubsub name, topic, the decoded `CloudEvent` and headers as metadata.
- CloudEvent decoding:
  - accepts `data`, `data_base64` (the raw-payload wrapping) and non-JSON `datacontenttype`
  - accepts `time` with fractional seconds and with `Z`
  - an unparseable `time` gives `null` and does not fail
  - Dapr extension fields such as `traceparent`, `pubsubname` and `topic` do not break decoding
- Bulk delivery for a bulk-enabled subscription calls the handler once per entry. The response is `200` with a
  `statuses` entry for every `entryId`. One throwing entry is `RETRY` while the others keep their own status.
  `event` may be a CloudEvent object or a raw value.
- Two handlers on the same route, or a topic route on a reserved path, throw at build.

## Verification

- Unit tests post fixture bodies shaped like Dapr 1.19 deliveries: a full CloudEvent with `traceparent`, a raw-payload
  CloudEvent with `data_base64`, and a bulk envelope with mixed entries. Assert the response JSON and the handler
  calls.
- A `Subscription` positional-constructor regression test.
- The unit suite, `composer lint` and `composer analyze` are clean.
- CI-only: the sidecar accepting the discovery document and delivering single and bulk events is proven in ticket 04.

## Done when

Discovery, single and bulk delivery are tested and green, and the existing pub/sub tests still pass.
