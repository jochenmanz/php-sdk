---
status: todo
depends_on: []
---

# 025/04 — Unify JSON-object response decoding, inline `ActorHandler::decodeAs()`, and drop stale `MetadataResponse` attribute

Spec: [025 Bridge Hardening, Config Unification & Handler Polish](../spec.md) (Criterion **C3**).

## Outcome

Give HTTP handlers one typed JSON-object/array decoding helper on `JsonHelper` (eliminating 9 inconsistent narrowing blocks, 1 inline IIFE, and ~6 `@mago-expect` suppressions), inline the live 1-line `ActorHandler::decodeAs()` wrapper into `getActorStateAsync()`, and remove stale `#[\AllowDynamicProperties]` from `MetadataResponse`.

## Completion Boundary

- Add a typed JSON-array decoding helper on `src/Helpers/JsonHelper.php` and adopt it for array-shaped responses across `AlphaResponse`, `ConfigurationHandler`, `ConversationHandler`, `JobsHandler`, `ActorHandler` (e.g., removing the inline IIFE in `getActorReminderAsync()`), `LockHandler`, and `MetadataHandler` (removing redundant `@mago-expect` suppressions).
- Preserve mixed JSON decoding (`JsonHelper::decode()`) in `ActorHandler::getActorStateAsync()` so scalar JSON values (such as JSON strings hydrated into `DateTimeImmutable`) continue working; inline the live 1-line `ActorHandler::decodeAs()` helper (`Hydrator::hydrate($as, ...)`) directly at `src/Client/Handlers/ActorHandler.php:128` and delete `decodeAs()`.
- Remove `#[\AllowDynamicProperties]` from `src/Client/MetadataResponse.php`.
- Add focused tests for typed actor state hydration via `ActorHandler::getActorState()` and malformed/non-array JSON responses across affected handlers (`LockHandler`, `MetadataHandler`, `JobsHandler`).

## Contracts to Preserve

- `204` empty-body semantics (`StateHandler::get`, `ConfigurationHandler::get`, `SecretsHandler::get`, `PubSubHandler::publishBulk`) and `null`-body semantics (`JobsHandler::get`, `SecretsHandler::get`, `ActorHandler::getActorReminder`).
- Scalar and DTO hydration on `ActorHandler::getActorState($actor, $key, $as)` (`tests/HandlerResponseTypeTest.php`).

## Verification

```bash
composer analyze && composer lint && ./vendor/bin/phpunit -c phpunit.xml tests/ActorStateTest.php tests/HandlerResponseTypeTest.php tests/LockHandlerTest.php tests/MetadataHandlerTest.php tests/JobsHandlerTest.php tests/ConfigurationHandlerTest.php tests/ConversationHandlerTest.php tests/AlphaDataHandlersTest.php
```
