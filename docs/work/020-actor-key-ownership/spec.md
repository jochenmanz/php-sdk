# Centralize actor key ownership

**Status:** Implemented and verified on `main` above `26e500f751cee5ae6ff05e3d4914e0943b1e4dd6`.

Draft recorded on 2026-11-19 after spec 011 shipped at `fb747b4`; compatibility dispositions finalized on 2026-11-21 at `26e500f751cee5ae6ff05e3d4914e0943b1e4dd6`. [Shipped spec 011](../011-hosted-actor-identity/spec.md) · [Design draft and evidence](brainstorm.md) · [Architecture audit](../architecture-audit.md)

- [020/01 Deterministic Fiber schedule harness](tickets/01-deterministic-fiber-schedule-harness.md)
- [020/02 Define KeyLedger and model tests](tickets/02-key-ledger-and-model-tests.md)
- [020/03 Migrate ActorRuntime to KeyLedger](tickets/03-migrate-runtime-to-key-ledger.md)
- [020/04 Enforce fresh instances and remove ambient scopes](tickets/04-enforce-fresh-instances-and-remove-ambient-scopes.md)
- [020/05 Callback error attribution and documentation](tickets/05-callback-error-attribution-and-docs.md)

## Outcome

Give each actor key one authoritative lifecycle record in `Dapr\Actors\Internal\KeyLedger`. Admission, activation, turn entry/exit, nested rollback, outermost settlement, cache cleanup, and Fiber-unwind transitions change that record synchronously without running hooks, calling adapters, or logging. Effects that can suspend (`ObjectFactory::create()`, `CacheInterface::reset()`, `CacheInterface::flushCache()`, `CacheInterface::clearActor()`, `Actor::onActivation()`, `Actor::onDeactivation()`, loan callables, and `ActorHandler::saveStateTransaction()`) run outside the transition and carry a generation-bound ticket. After an effect resumes or unwinds, its ticket determines whether it can still update the record. This prevents an old operation from clearing a replacement's cache, committing over concurrent turns, or releasing a key while another operation still owns it.

## Implementation order

1. Start with a small, deterministic Fiber schedule harness against the merged runtime (`020/01`). Replay the known schedules for lost writes during settlement (outermost commit and nested rollback suspension), duplicate cache clearing, and abandoned Fibers. Record which cases already pass and which reproduce an open gap. Run each schedule with controlled seams and verify that the harness can detect a deliberately broken guard.
2. Define and test the pure `KeyLedger` transitions before wiring them into `ActorRuntime` (`020/02`). Give rollback exclusive ownership of shared state (`RollingBackNested` with `NestedRollbackTicket`). Cover a cache reset that suspends while another Fiber attempts to enter or finish a turn. Keep a nested loan's normal return (`Shared`) distinct from acknowledgement of the enclosing transaction (`SettleTicket(Commit)`).
3. Specify and test cancellation (Fiber unwind) during activation, active turns, nested rollback, commit and rollback settlement, and cache clearing (`020/02` and `020/03`). Give every ticket an exit path that needs no suspending work during Fiber destruction. If a commit might have reached the sidecar without a known acknowledgement, or if cache cleanup fails or unwinds, mark the key `dirty` in the ledger so the next activation clears stale disk cache (`clearFirst = true` before `resolveStates()`) before reading. Cover successful recovery and cleanup failure.
4. Migrate `ActorRuntime` in reviewable slices (`020/03`–`020/05`). Demonstrate that no new turn can mutate state during settlement or nested rollback, one operation owns each cleanup, and a late completion cannot evict a replacement. Enforce one fresh `Actor` instance per live activation, remove ambient Fiber/instance scope maps (`ReferenceScope`, `HelperReferences`, `$turns`, `$helperScopes`, `deactivateAddressed()`), and attribute callback-level `404` and `503` errors exclusively through `CallbackLoan`. Run the actor, framework, and integration suites before delivery.

## Ownership model (`KeyLedger`)

`KeyLedger` owns four private structures and performs no I/O, reflection, or logging:

1. `$slots` (`array<string, Activating|Active|RollingBackNested|Settling|Clearing|Evicting>`): at most one live slot per canonical key (`json_encode([$reference->getActorType(), $reference->getActorId()], JSON_THROW_ON_ERROR)`).
2. `$byInstance` (`\WeakMap<Actor, string>`): maps each currently held `Actor` instance to its single owning key from the moment `bindInstance()` succeeds until the slot vacates.
3. `$unheldDeactivating` (`\WeakMap<Actor, array{reference: ActorReference, stepId: int}>`): reserves any unheld `Actor` instance with a single-step reservation ID allocated from `$nextGen` while its `Evicting` (`onDeactivation()` and cache clear) or `UnheldLiveCollision` (`onDeactivation()`) step runs. While reserved, any second `beginDeactivateInstance($actor, ...)` on that instance—including on the same key after the original live slot vacates—is refused with `ActorBusy`, and `bindInstance()` refuses to bind the instance to any activation. The entry is released only when the matching single-step `stepId` finishes or unwinds (`finishEvict`/`unwindEvict` or `finishUnheldCollision`/`unwindUnheldCollision`), so stale tickets cannot release a newer reservation.
4. `$dirty` (`array<string, true>`): keys whose previous commit, post-commit cache flush, rollback, cache clear, or Fiber unwind left disk cache state uncertain or dirty.

### Slot variants and retention

- `Retention`: monotone enum `Keep (0) < Drop (1) < Clear (2) < Poison (3)` with `raise(Retention $other): self`.
  - `Keep`: retain activation in `Active(turns: 0)` after outermost commit succeeds.
  - `Drop`: vacate slot after outermost settlement (commit of a surviving outer turn's post-rollback writes, or rollback when the outermost turn failed) without requesting cache eviction.
  - `Clear`: clear actor cache (`Clearing`) after outermost commit or rollback.
  - `Poison`: a nested turn unwound or finished while another turn's nested rollback was suspended; the outermost turn must never commit and must roll back, vacate, mark the key `dirty`, and fail its call.
- `Activating(int $gen, ActorReference $reference, bool $clearFirst, ?Actor $actor = null)` — exclusive while `clearActor()` (if `$clearFirst`), `ObjectFactory::create()`, `resolveStates()`, helper binding, and `onActivation()` run.
- `Active(int $gen, ActorReference $reference, Actor $actor, array $states, int $turns, Retention $retention, bool $hookCalled)` — idle when `$turns === 0` (`$retention === Keep`, `$hookCalled === false`); shared by reentrant/nested turns when `$turns > 0`.
- `RollingBackNested(int $gen, ActorReference $reference, Actor $actor, array $states, int $turns, Retention $retention, bool $hookCalled)` — exclusive while a nested turn that threw or a deactivated turn rolls back shared `$states` (`CacheInterface::reset()`). While in `RollingBackNested`:
  - Any new turn admission (`admitTurn`) or deactivation (`beginDeactivateInstance`) is refused with `Busy` (`ActorBusy`).
  - If an already-running enclosing turn finishes (`leaveTurn`) while `CacheInterface::reset()` is suspended in another Fiber, `leaveTurn` decrements `$turns`, raises `$retention` to `Retention::Poison`, marks the key `dirty`, and returns `PoisonedTurn` (keeping the slot in `RollingBackNested` even when `$turns` reaches `0`); when `finishNestedRollback()` resumes with `$turns === 0`, it transitions `RollingBackNested -> Settling(RollBack, Poison)` and returns the deferred `SettleTicket` so no commit or second rollback can overlap the in-flight reset.
  - When `finishNestedRollback($ticket, ok: true)` completes with `$turns > 0`, the slot returns to `Active`; if `ok: false` or unwound, `$retention` raises to `Retention::Poison` and the key is marked `dirty`.
- `Settling(int $gen, ActorReference $reference, Actor $actor, array $states, SettleOp $op, Retention $retention)` — exclusive (`SettleOp::Commit` or `SettleOp::RollBack`) after the last turn (`$turns === 1 -> 0`) exits. Refuses all new turns and deactivations with `Busy`.
- `Clearing(int $gen, ActorReference $reference, ?Actor $actor, array $states)` — exclusive while `CacheInterface::clearActor()` runs for a retiring or failed activation. Holds `$actor` in `$byInstance` until `finishClear()` or unwind so direct `deactivateActor($actor)` during clearing is refused with `Busy` under the activation's reference.
- `Evicting(int $gen, ActorReference $reference)` — exclusive on a key that had no live slot while an unheld instance's `onDeactivation()` and `CacheInterface::clearActor()` run. Refuses concurrent turns, activations, and deactivations on that key with `Busy`.

### Tickets and non-suspending Fiber unwind

Every ticket (`ActivationTicket`, `TurnTicket`, `NestedRollbackTicket`, `SettleTicket`, `ClearTicket`, `EvictTicket`) carries `$key` and `$gen` (and `TurnTicket` carries `$turnId` and `$isDeactivationTurn`). Every runtime scope that holds a ticket closes it in `finally`:

- Normal completion calls the corresponding finish transition (`finishActivation`, `leaveTurn`, `finishNestedRollback`, `finishSettle`, `finishClear`, `finishEvict`).
- If the Fiber is destroyed while suspended (`finally` runs without normal completion), the `finally` block calls the synchronous `unwind*($ticket)` transition on `KeyLedger`, which performs no suspending call:
  - `unwindActivation(ActivationTicket)`: removes `$actor` from `$byInstance` if bound, vacates `$slots[$key]`, sets `$dirty[$key] = true` (unless `$clearFirst` already succeeded and no state was written, or conservatively always sets `$dirty[$key] = true` if state resolution started).
  - `unwindTurn(TurnTicket)`: if `$turns > 1` (in `Active` or `RollingBackNested`), decrements `$turns` and raises `$retention` to `Retention::Poison` plus `$dirty[$key] = true`; if `$turns === 1`, removes `$actor` from `$byInstance`, vacates `$slots[$key]`, and sets `$dirty[$key] = true`.
  - `unwindNestedRollback(NestedRollbackTicket)`: sets `$dirty[$key] = true`; if `$turns > 0`, raises `$retention` to `Retention::Poison` and restores `Active` so remaining turns unwind/fail deterministically; if `$turns === 0`, removes `$actor` from `$byInstance` and vacates `$slots[$key]`.
  - `unwindSettle(SettleTicket)`: removes `$actor` from `$byInstance`, vacates `$slots[$key]`, and sets `$dirty[$key] = true`.
  - `unwindClear(ClearTicket)`: removes `$actor` from `$byInstance` if present, vacates `$slots[$key]`, and sets `$dirty[$key] = true`.
  - `unwindEvict(EvictTicket)`: vacates `$slots[$key]` and sets `$dirty[$key] = true`.

## Agreed compatibility and behavioral decisions

- **D1 — One fresh `Actor` instance per live activation:**
  - `ObjectFactory::create()` must return an `Actor` instance that is not currently held in `$byInstance` by another live slot (`Activating`, `Active`, `RollingBackNested`, `Settling`, or `Clearing`).
  - If `bindInstance($ticket, $actor)` finds `$actor` already in `$byInstance`, the ledger refuses the binding (`DuplicateInstance($existingKey)`), logs a critical diagnostic naming both keys, marks the new activation failed (`404 ERR_ACTOR_NOT_FOUND`), and leaves the existing holder untouched.
  - Once a slot finishes clearing or vacates, its instance is removed from `$byInstance`, so sequential reuse of an instance after full deactivation and cloning a prototype instance remain valid.
  - Because each live activation owns a distinct `Actor` instance, `ActorTrait::$reference` holds that activation's inbound `ActorReference` directly for its entire lifetime. `Dapr\Actors\Internal\ReferenceScope`, `Dapr\Actors\Internal\HelperReferences`, `ActorRuntime::$turns`, `ActorRuntime::$helperScopes`, and `ActorRuntime::deactivateAddressed()` are removed.
- **D2 — Deactivation of a live activation runs as a turn and commits hook writes:**
  - Both `DELETE /actors/{type}/{id}` (`ActorCallbacks::deactivate()`) and direct `ActorRuntime::deactivateActor($actor, $actorType)` on a held instance enter a deactivation turn via `KeyLedger` (`beginDeactivateByKey` / `beginDeactivateInstance`), raising `$retention` to `Retention::Clear`.
  - When `claimDeactivationHook($ticket)` returns `true`, `onDeactivation()` runs inside the turn before state settlement. Any state mutations made by `onDeactivation()` are committed via `saveState()` when the outermost turn leaves (`SettleOp::Commit`), followed by `Clearing` (`clearActor()`). When no state properties were modified, `saveState()` has an empty transaction and sends no HTTP request.
  - If `$actor` is held in `Activating`, `RollingBackNested`, `Settling`, or `Clearing`, `deactivateActor()` throws `ActorBusy` (`503` on the callback when it is the callback's own admission refusal).
- **D3 — `onDeactivation()` runs at most once per activation generation:**
  - `Active::$hookCalled` transitions from `false` to `true` on the first deactivation turn that claims the hook (`claimDeactivationHook`). Any reentrant or subsequent deactivation on the same generation is a no-op on the hook while keeping `$retention >= Retention::Clear`.
- **D4 — Deactivation of an unheld instance holds vacant keys in `Evicting`:**
  - When `deactivateActor($actor, $actorType)` is called with an `Actor` instance not in `$byInstance`, target key resolution uses `$actorType ?? declaredType($actor)` and `(string) $actor->getId()`.
  - If the target key is vacant, `KeyLedger` places `Evicting($gen, $reference)` in `$slots[$key]` (clearing `$dirty[$key]` only when `finishEvict($ticket, ok: true)` succeeds). Concurrent turns, activations, or deactivations on that key receive `ActorBusy` while `onDeactivation()` and `clearActor()` run.
  - If the target key is currently live with another instance (`Activating`, `Active`, `RollingBackNested`, `Settling`, or `Clearing`), `KeyLedger` reserves the unheld `$actor` in `$unheldDeactivating` with a single-step `UnheldLiveCollision` ticket while `onDeactivation()` runs on the unheld `$actor`, leaving the live slot and its cache untouched and logging a warning (`011-R1`). Even if the live slot finishes and vacates while the unheld instance's `onDeactivation()` hook is suspended, the `$unheldDeactivating` reservation remains active until `finishUnheldCollision()` / `unwindUnheldCollision()`, refusing any concurrent `deactivateActor($actor)` with `ActorBusy` and any `bindInstance()` of `$actor` with `NotFound`.
- **D5 — Post-commit `clearActor()` failure marks the key `dirty` and propagates the failure:**
  - When `SettleOp::Commit` succeeds and transitions to `Clearing`, a failure in `CacheInterface::clearActor()` calls `finishClear($ticket, ok: false)` (which vacates the slot and marks `$dirty[$key] = true` so the next activation clears stale disk cache before reading) and propagates the exception (`500 ERR_CALLBACK_FAILED` on the callback).
- **D6 & D11 — Dirty-key recovery before `resolveStates()`:**
  - Any failed or unacknowledged `SettleOp::Commit` (or failed post-commit `flushCache()`), failed `clearActor()`, or unwound ticket marks `$dirty[$key] = true`.
  - When `admitTurn` / `beginDeactivateByKey` starts `Activating` on a dirty key, `ActivationTicket::$clearFirst` is `true` and `$dirty[$key]` is consumed only after the pre-activation `clearActor()` succeeds.
  - In `ActorRuntime`, when `$ticket->clearFirst` is `true`, `clearEachStateCache()` runs **before** `resolveStates()` constructs any `ActorState` / `FileCache` (because `FileCache::__construct()` loads existing disk files on construction and `MemoryCache::reset()` only clears in-memory data). If that pre-activation `clearActor()` throws, `failActivation($ticket, clearSucceeded: false)` keeps `$dirty[$key] = true` and maps the failure to `NotFound` (`404 ERR_ACTOR_NOT_FOUND`).
- **D7 — Callback error attribution for `404` and `503` via `CallbackLoan`:**
  - `CallbackLoan` records both callback-owned admission refusal (`ActorBusy` -> `503 ERR_ACTOR_BUSY`) and callback-owned lookup/registration/activation failure (`NotFound` -> `404 ERR_ACTOR_NOT_FOUND`) before the user loan runs.
  - Any `NotFound` or `ActorBusy` thrown from inside the user loan (such as a turn calling an unregistered or busy peer actor and not catching it) is not recorded on the outer `CallbackLoan` and is mapped by `DaprAppHandler` to `500 ERR_CALLBACK_FAILED`.
- **D8 — Non-interfering diagnostic logging (`diagnose()`):**
  - All runtime diagnostic logging (`warning`, `critical`, `error`) runs outside `KeyLedger` transitions through a `diagnose(callable $log): void` helper that catches and ignores `\Throwable` from the logger so a throwing PSR-3 logger never alters state ownership, cleanup, or HTTP status codes.
