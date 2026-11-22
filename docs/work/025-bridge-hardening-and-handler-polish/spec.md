---
status: agreed
priority: 5
depends_on: []
---

# Bridge Hardening, Config Unification & Client Handler Polish (Audit Tier 2)

**Source:** Cross-SDK architecture audit at revision `77ee369` (Tier 2 Ranks 10 & 12a/c; Audit Parts 1 & 6).

- [025/01 Fix DaprCachePool regex false-rejection, omit unauthenticated signature, simplify expiresAfter](tickets/01-dapr-cache-pool-regex-and-item-cleanup.md)
- [025/02 Switch DaprCachePool bulk ops to getBulk/deleteBulk and extract codec](tickets/02-dapr-cache-pool-bulk-and-codec.md)
- [025/03 Consolidate Laravel config reading and share IntervalHelper duration parser](tickets/03-laravel-config-and-interval-helper.md)
- [025/04 Unify JSON-object response decoding, inline ActorHandler::decodeAs, and drop stale MetadataResponse attribute](tickets/04-client-handler-json-and-path-cleanup.md)
- [025/05 Extract private path helpers in SearchHandler and VectorHandler and update DaprClient docblock](tickets/05-search-vector-path-helpers-and-docblock.md)

## Problem

1. **`DaprCachePool` & `DaprCacheItem`:** `DaprCachePool` (335 LOC, 3 `@mago-expect` suppressions, 5 recent security/correctness commits) uses a regex `/[OC]:\d+:"/` that falsely rejects valid plain strings like `'O:3:"foo"'` when unauthenticated, computes a meaningless empty-key HMAC when `$serializationKey === null`, executes N+1 HTTP calls in `getItems()`/`deleteItems()`, and `DaprCacheItem::intervalToSeconds()` round-trips `DateInterval` through string parsing.
2. **Fragmented bridge config parsing:** Laravel splits `actors_config` across `ActorSettingsReader` and 3 inconsistent `DaprServiceProvider` helpers (throwing `TypeError` instead of `InvalidArgumentException`), silently swallows invalid `client.*` types, parses `dapr.subscriptions` twice, and duplicates ISO-8601/seconds duration validation with Symfony `Configuration.php`.
3. **Duplicated client handler JSON decoding & path boilerplate:** Handlers re-implement JSON-to-array decoding 9 different ways (with 6 `@mago-expect` suppressions and unguarded array subscripting in `LockHandler`), `ActorHandler::decodeAs()` is a live 1-line pass-through wrapper (`Hydrator::hydrate($type, $value)` at `ActorHandler.php:128`), `MetadataResponse` carries stale `#[\AllowDynamicProperties]`, `SearchHandler`/`VectorHandler` repeat inline path encoding 15 times, and `DaprClient`'s docblock omits `binaryStore`/`search`/`vector`.

## Desired Behavior & Observable Criteria

- **C1 (`025/01`–`025/02`):** `DaprCachePool` rejects objects directly during the graph walk when unauthenticated (no `/[OC]:\d+:"/` regex; `'O:3:"foo"'` round-trips cleanly), omits `signature` when `$serializationKey === null`, uses `DateTimeImmutable::add()` in `DaprCacheItem::expiresAfter()`, uses `StateHandler::getBulk()`/`deleteBulk()` for bulk cache operations, and extracts its envelope codec into a focused internal collaborator (dropping its `@mago-expect` suppressions).
- **C2 (`025/03`):** Laravel reads all `actors_config` and `client.*` settings through one consistent validation path raising `InvalidArgumentException` with dotted key paths, and shares duration-without-months/years parsing with Symfony via `IntervalHelper`.
- **C3 (`025/04`):** `JsonHelper` provides one typed JSON-object/array decoder used across handlers and `AlphaResponse`; `ActorHandler::decodeAs()` is inlined into `getActorStateAsync()` with typed hydration tests; malformed/non-array JSON responses are covered; `MetadataResponse`'s `#[\AllowDynamicProperties]` is removed.
- **C4 (`025/05`):** `SearchHandler` and `VectorHandler` use private path helpers; `DaprClient`'s class docblock lists `binaryStore`, `search`, and `vector`.

## Constraints & Exclusions

- PSR-6 `CacheItemPoolInterface`/`CacheItemInterface`, codec v1 authenticated HMAC envelope format, legacy unversioned read compatibility, and zero user `__serialize`/`__wakeup` invocation are preserved.
- Excludes `IdempotentRetry` retry-safety redesign (covered by Tier 3-2 `architect`) and retiring dead bridge config keys `grpc_port`/`log_level`/`state.default_store` (covered by Tier 3-4 `architect`).
