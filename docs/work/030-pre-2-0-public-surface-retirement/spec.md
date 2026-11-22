---
status: agreed
priority: 10
depends_on: []
---

# Pre-2.0 Public Surface Retirement & Contract Alignment (Audit Tier 3-4)

**Source:** Opus `architect` Design assessment at revision `77ee369` (`2.0.0 (unreleased)`). Verified against last 1.x commit (`82c7283`): none of `HistoryEventArrays`, `WorkflowRuntime`/`Registry`, `PubSubConfiguration`, Symfony/Laravel bridge config keys, `ActorStateManager`, or `DaprLockStore` existed in 1.x (only `ActorState` and `SaveStateFailure` did).

- [030/01 Move HistoryEventArrays and FailureDetails::fromHistory to tests/Mocks and narrow execute()](tickets/01-retire-history-event-arrays.md)
- [030/02 Delete WorkflowRuntime::create and deprecated Registry aliases](tickets/02-delete-workflow-aliases.md)
- [030/03 Remove dead Symfony config keys and container parameters](tickets/03-remove-dead-symfony-config.md)
- [030/04 Remove dead Laravel config keys and PubSubConfiguration binding](tickets/04-remove-dead-laravel-config.md)
- [030/05 Delete PubSubConfiguration and DaprAppBuilder::pubSubConfiguration()](tickets/05-delete-pubsub-configuration.md)
- [030/06 Unify SaveStateFailure wrapping in ActorState::saveBatch()](tickets/06-unify-actor-save-state-failure.md)
- [030/07 Dissolve ActorStateManager into ActorRuntime](tickets/07-dissolve-actor-state-manager.md)
- [030/08 Reshape DaprLockStore to a fixed lease with SETNX-faithful tests](tickets/08-dapr-lock-store-fixed-lease.md)

## Agreed Design

All four candidates are removed or reshaped before tagging `2.0.0` rather than shipping dead/broken surfaces into `2.x`:
- **D1 (`030/01`–`030/02`):** Narrow `OrchestrationExecutor::execute()` to `list<HistoryEvent>`, move `HistoryEventArrays` and `FailureDetails::fromHistory()` into `tests/Mocks/`, construct the generic failure directly in `HistoryEventMapper`, and delete `WorkflowRuntime::create()`, `Registry::markRunning()`, and `Registry::isRunning()`.
- **D2 (`030/03`–`030/05`):** Delete dead config keys (`grpc_port`, `log_level`, `pubsub.default`, `state.default_store`), Symfony parameters (`dapr.grpc_port`, `dapr.log_level`), Laravel env reads and `DaprServiceProvider::stringConfig()`, `PubSubConfiguration`, and `DaprAppBuilder::pubSubConfiguration()`. Declaration-only subscriptions (listed by discovery, served by the app/framework) survive via `DaprAppBuilder::topic($subscription)` with default `$handler = null`.
- **D3 (`030/06`–`030/07`):** Move `DaprException` → `SaveStateFailure` wrapping into `ActorState::saveBatch()` and dissolve redundant `ActorStateManager` into `ActorRuntime::__construct(ActorConfig, ObjectFactory, LoggerInterface, ?ActorHandler = null)` (routing runtime commits through `ActorState::saveBatch()` and fixing the inaccurate 1.x snippet in `UPGRADE-2.0.md:169-180`).
- **D4 (`030/08`):** Reshape `DaprLockStore` to a fixed `float $lease = 300.0` constructor option: `save()` acquires for `$lease` and records the deadline; `putOffExpiration($ttl)` never calls `TryLock` a second time (throws `LockAcquiringException` if `$ttl > $lease`, otherwise clamps to remaining lease). Trade-off: crashed holders block for up to 300s instead of 30s.

**Cross-spec ordering:**
- `030/01` depends on `024/03` (keeps priority order clean while avoiding conflicts in `OrchestrationExecutor.php`).
- `030/04` depends on `025/03` (removes `DaprServiceProvider::stringConfig()` once the retained `PubSubConfiguration` binding is deleted).
- `030/07` depends on `029/06` and `030/06` (preserves `029/06`'s `clearRetired()` cleanup and `030/06`'s `saveBatch()` contract).
- `030/08` depends on `021/05` (which deletes `DaprLockStore::waitAndSave()`).
