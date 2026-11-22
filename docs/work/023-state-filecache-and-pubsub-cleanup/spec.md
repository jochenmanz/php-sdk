---
status: agreed
priority: 3
depends_on: []
---

# State, FileCache & PubSub Correctness and Hot-Path Cleanup (Audit Tier 2)

**Source:** Cross-SDK architecture audit at revision `77ee369` (Tier 2 Ranks 7, 9, 12b; Audit Parts 3 & 5).

- [023/01 Stage and validate object-state loads in StateManager before mutating](tickets/01-staged-object-state-loading.md)
- [023/02 Make FileCache directory creation lazy, clearActor O(1), and clean up ActorCacheTest](tickets/02-file-cache-lazy-dir-and-o1-clear.md)
- [023/03 Make FileCache writes atomic and fix FileWriter handle leak](tickets/03-atomic-file-cache-writes.md)
- [023/04 Move CloudEvent content-type ownership from Topic into PubSubHandler](tickets/04-pubsub-cloudevent-content-type.md)
- [023/05 Keep SubscriptionPhase::Closed terminal and tighten StreamingSubscription seam](tickets/05-streaming-subscription-terminal-closed.md)

## Problem

1. **Live-mutation object loading (`StateManager` ↔ `TransactionalState`):** `StateManager::loadObject()` mutates target properties incrementally during bulk hydration, forcing `TransactionalState` to carry magic `Loading`-phase bypasses in `__set()`/`__unset()`, `DeclaredProperties::restoreDefaults()`, and `StateHelpers`. Partial failures during direct `loadObject()` or a second `TransactionalState::begin()` reload still leak corrupted state.
2. **`FileCache` hot-path thrashing & crash window:** `FileCache::__construct()` eagerly creates directories on disk (so `ActorRuntime::clearCache()` creates a directory only to delete it), `clearActor()` calls `scandir(sys_get_temp_dir())` in O(N), `FileWriter::write()` truncates in place with `fopen('w')` and leaks `$handle` on write/flush failure, and `ActorCacheTest` leaves directories behind in `/tmp`.
3. **PubSub protocol & lifecycle defects:** `PubSubHandler::publishAsync()`/`publishBulkAsync()` do not set `application/cloudevents+json` for `CloudEvent` payloads (that rule lives only in the unused `Topic` wrapper). `StreamingSubscription::processNext()` resets `SubscriptionPhase::Closed` back to `Open` and cancels the stream twice on cancel-then-throw or read-error-after-cancel, uses magic ints `0/1/2`, and exposes internal `SubscriptionPhase` in the public `Dapr\PubSub` namespace.

## Desired Behavior & Observable Criteria

- **C1 (`023/01`):** `StateManager` stages and validates all bulk items before applying values or ETags; `TransactionalState::begin()` swaps state atomically after staging; `StateHelpers.php` and `DeclaredProperties::restoreDefaults()` are deleted; partial load failures leave both direct `loadObject()` targets and reloaded `TransactionalState` objects untouched.
- **C2 (`023/02`–`023/03`):** `FileCache::__construct()` performs no `mkdir()`, `clearActor()` uses O(1) ancestor checks instead of `scandir()`, `flushCache()` writes atomically via temp-file + `rename` with no leaked file handles, and `ActorCacheTest` cleans up its temp directories in `tearDown()`.
- **C3 (`023/04`):** `PubSubHandler::publishAsync()` and `publishBulkAsync()` own the `CloudEvent` → `application/cloudevents+json` rule; duplicate logic is removed from `Topic::publish()`.
- **C4 (`023/05`):** `SubscriptionPhase::Closed` is terminal in `StreamingSubscription` (`$stream->cancel()` runs at most once), magic ints `0/1/2` are replaced with `TopicEventResponseStatus` constants, `SubscriptionPhase` moves to `Dapr\PubSub\Internal`, and `StreamingSubscriptionIntegrationTest` uses `StreamingSubscription::connect()`.

## Constraints & Exclusions

- Public `StateManager`, `TransactionalState`, `Topic`, `PubSubHandler`, `StreamingSubscription`, `CacheInterface`, and `FileCache` signatures remain compatible.
- `Dapr\State\FileWriter` remains present (hardened with `finally { fclose(); }` / atomic write) unless a separate deprecation/removal decision is made.
- Excludes `StateItem` null-consistency semantics (Tier 4) and `PubSubConfiguration` retirement (Tier 3 `architect`).
