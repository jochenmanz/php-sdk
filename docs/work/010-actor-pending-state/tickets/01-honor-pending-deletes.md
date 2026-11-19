# 010/01 Keep pending deletes authoritative

[Spec](../spec.md). No dependencies.

Have actor state consult its pending operation before reading through the cache. Characterize how an absent property with a declared default should read, then preserve that contract after a pending delete without caching the pre-commit value. Keep the write and commit APIs.

Use a fake sidecar and an isolated real file cache. Start with a remote value, unset it, read it and check presence in the same turn, commit, then load a fresh cache. Assert that no read before commit fetches the old value and no later read serves stale data. Verify rollback restores the committed value and a later upsert supersedes the delete. Run actor state and activation lifecycle regressions.

## Execution record (2026-11-19, Opus 5.5, base `3d18eb864dbcd4f303c453a86e0c33a81eecc424`)

Status: implemented and verified locally; ready for independent review.

Change:

- `ActorState::__get()` and `__isset()` read through one `currentValue()`. A key whose last pending operation is a delete
  answers with `absentValue()` (the declared default, else `null`), without a sidecar read and without writing the cache.
  `loadKey()` uses the same `absentValue()` for a key the sidecar does not hold, so both paths share one rule.
- `Transaction::hasPendingDelete(string $key)` reports whether the key's last pending operation is a delete. It is
  additive on a public class. Rollback, a successful commit and an upsert after the delete all clear it, because they
  replace the transaction or the key's entry.
- `docs/actors.md` states the absent and pending-delete read rule.

Compatibility decisions:

- Absent semantics are unchanged and characterized: a missing key reads as the declared default or `null`; `isset()` is
  `value !== null`, so a deleted key with a non-null default (`string $state = 'initial'`) stays `isset() === true`,
  exactly as an absent key already did. Hydrated (class-typed) properties pass through `Hydrator::resolveFromProperty()`
  as before.
- No change to `__set()`, `__unset()`, `saveBatch()`, `rollBack()`, failed-commit retention, cache flush handling or the
  runtime's outermost-turn and deactivation ordering.

Red/green (`tests/ActorPendingDeleteTest.php`: a fake sidecar that applies committed transactions only, and a real
`FileCache` under a unique actor ID, removed in `tearDown()` together with the test's empty actor-type directory):

- Red at base: 4 of 5 failed, each with `'initial'` expected and `'remote'` actual for a same-turn read after `unset()`.
  The fifth (write after unset) already passed at base and guards the upsert path.
- A scratch probe at base showed the persisted symptom: same-turn read `'remote'`, sidecar empty after commit, fresh
  `FileCache` still `'remote'`. After the fix: read `'initial'`, fresh cache `<absent>`.
- Green: 5 tests, 39 assertions. They cover unset then read and `isset()` with and without an earlier read, no sidecar
  read of the deleted key before commit, no deleted key in the flushed `FileCache`, a fresh activation reading the
  absent value, rollback reading the committed value with no commit sent, an upsert after unset (including a
  `DateTimeImmutable` property) being read, committed and served from a fresh cache, and a rejected commit keeping the
  delete pending until the retry succeeds.

Verification:

- Focused: `ActorPendingDeleteTest`, `ActorStateTest` (failed commit, unacknowledged commit, flush failure, batch
  ordering), `ActorLifecycleTest` (nested turns, outermost commit, deactivation), `ActorTest`,
  `ActorRuntimeWithoutContainerTest`, `ActorCacheTest`, `FileCachePathsTest`, `TransactionalStateTest`, `StateTest`:
  OK.
- Full `phpunit -c phpunit.xml`: 1200 tests, 4652 assertions, OK with 27 PHPUnit notices. The base test files give
  1195 tests with the same 27 notices.
- `mago lint`: no issues. `mago fmt --check` and `mago analyze` report 7 unformatted files and 18 issues (10 errors,
  8 warnings); a pristine export of the base reports the same counts, and none is in a changed file. The changed files
  format clean. Mago's configured source is `src` only; linting the new test file directly leaves 6 warnings
  (`single-class-per-file` as in `ActorStateTest`, and `no-isset` on the `isset()` calls under test).

Not checked: native integration (`composer integration-tests`, Docker and a live sidecar). Other `CacheInterface`
implementations are not exercised, but the change only stops writing deleted keys to the cache.

## Round 1 repair verification

- 010-R1: a cold `isset()` on an undeclared property raises the original reflection error with no sidecar read,
  even if the sidecar holds the old key. The regression failed at `8334987` and passes after the repair.
- 010-R2: the rejected-delete test first persists the old value through an acknowledged turn. The old value
  remains in a fresh file cache after rejection and disappears after the acknowledged retry. Temporary source
  mutations that flushed on rejection or skipped the successful delete flush each failed this test.
- 010-R3: the actor guide explains that `isset()` reports a non-null default, including the example's zero.

Focused PHPUnit passed 63 tests with 199 assertions. Full PHPUnit passed 1,201 tests with 4,656 assertions.
Mago lint, changed-file formatting and diff checks passed. Live sidecar integration remains unverified.
