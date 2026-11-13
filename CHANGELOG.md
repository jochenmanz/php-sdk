# Changelog

All notable changes to this project are documented here. The project follows [Semantic Versioning](https://semver.org/).

## 2.0.0 (unreleased)

First release as `jochenmanz/dapr-php-sdk`, continuing `dapr/php-sdk` 1.2. Upgrading from 1.x needs code changes; see
[UPGRADE-2.0.md](UPGRADE-2.0.md).

### Added

- **Workflows.** An orchestration and activity runtime over gRPC (`Dapr\Workflow\Runtime\WorkflowRuntime`) with replay
  mismatch detection, fan-out and fan-in, typed task failures, activity and child-workflow retry policies, and task
  execution IDs. Workflow management over HTTP through `$client->workflow`.
- **App callback handler.** `Dapr\AppCallback\DaprAppHandler`, a PSR-15 handler for every sidecar-to-app call:
  actors, health, pub/sub discovery and single and bulk delivery, input bindings and jobs. `DaprAppBuilder` builds it
  without a container.
- **Framework bridges.** A Symfony bundle with a Messenger transport over pub/sub, a Lock store, and a PSR-6 cache
  pool over a state store. A Laravel service provider and facade. Object factories for php-di and any PSR-11
  container.
- **Building blocks.** Jobs, cryptography, conversation, configuration (get and subscribe), distributed lock,
  metadata, state queries and bulk publish.
- `DaprClient::create()` builds a complete client without a container.
- `WorkflowContext::getRandomId()` returns a distinct replay-stable ID on every call (version 2 by default).

### Changed

- Requires PHP 8.5 and targets Dapr 1.19. Guzzle 8.
- The client groups its calls by building block (`$client->state`, `$client->pubsub`, …).
- SDK methods and named arguments use camelCase.
- Consistency is the `Dapr\Consistency\Consistency` enum.
- Actor types are configured when an actor is registered and called, not with an attribute.
- Values are JSON-encoded and hydrated from declared types, without a configurable serializer.
- State, actor state and transactional state reject writes that would be lost, and failed state writes throw.
- The package depends only on Guzzle and PSR interfaces; containers, frameworks and gRPC are optional.

### Removed

- `Dapr\App`, its router, php-di configuration keys and route parameter injection.
- The deprecated 1.x clients and helpers: `Dapr\DaprClient`, `Dapr\Client`, `DaprClientBuilder`, `SecretManager`,
  `PubSub\Publish`, `PubSub\Subscriptions`, `StateManagerOld`, `TransactionalStateOld`.
- The actor proxy generators and the `#[DaprType]` attribute.
- The serialization and deserialization framework and `Dapr\Formats`.
