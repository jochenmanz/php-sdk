# Honor pending deletes in actor state reads

Audit follow-up on 2026-11-19 at `cb4e017c82fa809428027185bbac8976149e16dd`. No work-item dependencies.

`ActorState` evicts a value and queues a delete on `unset()`. A subsequent read or `isset()` can treat the eviction as a cache miss, reload the pre-commit value from the sidecar, and put that value back into the cache. The successful delete then flushes the stale value to disk. [ActorState](../../../src/Actors/ActorState.php) · [ActorStateTest](../../../tests/ActorStateTest.php)

The state owner must distinguish a pending delete from a cache miss. Reads and presence checks observe the pending operation, with documented absent/default semantics. An upsert after delete is visible and commits normally. Preserve rollback, failed-commit behavior, and the single outermost actor transaction.

Verify unset, read, successful commit, and a fresh file-cache load in one scenario. Cover `isset()`, rollback, and an upsert after unset. The persisted delete must stay visible to a fresh activation even if the first turn read the property.

- [010/01 Keep pending deletes authoritative](tickets/01-honor-pending-deletes.md)

Status: [010/01](tickets/01-honor-pending-deletes.md) implemented and verified locally on 2026-11-19; awaiting
independent review. Its execution record holds the evidence and compatibility decisions.

## Round 1 repairs

Reviewed at `8334987a43758c7f51745c01a0aa87b63086eb4d`. All three findings were accepted. The repair restores
early declaration validation for cold `isset()` (010-R1), verifies persisted cache contents across a rejected and
retried delete (010-R2), and explains `isset()` with a non-null default in the actor guide (010-R3).
The [ticket execution record](tickets/01-honor-pending-deletes.md#round-1-repair-verification) holds the new evidence.

## Final review

Sol approved spec 010 and its ticket in round 2 at `90c548b315f17eba716a3402bb2067de86cef599`.
010-R1 through 010-R3 are resolved. Live sidecar integration and custom cache implementations remain unverified.

## Live sidecar follow-up

A disposable Dapr 1.19.0 and Redis 7.2.6 fixture exercised an actor write, an unset followed by a same-turn read,
and a read from a fresh PHP request backed by `FileCache`. At `3d18eb8`, both reads returned the old value.
At the reviewed `90c548b` revision, both read the declared default. Each run used a fresh sidecar fixture and
separate cache directory.
