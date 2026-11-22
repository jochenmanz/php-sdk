---
status: agreed
priority: 9
depends_on: []
---

# `KeyLedger` & `ActorRuntime` Post-PR-#15 Tightening (Audit Tier 3-3)

**Source:** Opus `architect` Design assessment at revision `77ee369` (preserving all Spec 020 invariants I1–I6, D1–D8, zero Fiber suspension inside `KeyLedger`).

- [029/01 Add KeyLedger::beginDeactivateHeld and stop ActorRuntime slot probing](tickets/01-begin-deactivate-held-seam.md)
- [029/02 Add KeyLedgerProbe, delete 7 test-only getters, and delete ActorActivationTest](tickets/02-key-ledger-probe-and-getter-removal.md)
- [029/03 Derive turns count from openTurns on Active and RollingBackNested](tickets/03-derive-turns-from-open-turns.md)
- [029/04 Use PHP 8.5 clone transitions for same-type slot copies in KeyLedger](tickets/04-clone-slot-transitions.md)
- [029/05 Replace SharedTurn and PoisonedTurn markers with TurnLeft enum](tickets/05-turn-left-enum.md)
- [029/06 Unify clearRetired helper in ActorRuntime and resolve inboundActivationKey](tickets/06-unify-clear-retired-helper.md)

## Agreed Design

- **Deactivation seam (D-C):** Add `KeyLedger::beginDeactivateHeld(Actor): ?TurnTicket`. `ActorRuntime` calls `beginDeactivateHeld($actor) ?? beginDeactivateInstance($actor, declaredReference(...))` so held instances never invoke user `getId()`/`getType()` (preserving R1) and `KeyLedger` never runs user closures (preserving I6).
- **Inspection seam (I-C):** Move the 7 test-only inspection getters off `KeyLedger` into `tests/Mocks/KeyLedgerProbe.php` (matching `BrokenGuardRuntime`'s existing reflection of `ActorRuntime::$ledger`).
- **PHP 8.6 / Mago 1.61 verified constraints:** `clone($slot, [...])` from `KeyLedger` requires `public public(set) readonly` properties on slot DTOs; a derived `$turns` property hook (`get => count($this->openTurns)`) requires `final class` with `readonly` properties rather than `readonly class`.
- **Local cleanups:** `enum TurnLeft { Shared; Poisoned; }` replaces `SharedTurn`/`PoisonedTurn`; one `clearRetired(ClearTicket): ?\Throwable` replaces `runClear()`/`runClearAfterFailedActivation()`; delete redundant `tests/ActorActivationTest.php` after a mutation check proves `KeyLedgerTest` catches a dropped `$openTurns` key check; remove `inboundActivationKey()` by folding `JsonException` into `resolveActor()`'s `catch (NotFound|\JsonException)` (preserving `404 ERR_ACTOR_NOT_FOUND` and `CallbackLoan` D7 attribution; an actor type that is both invalid UTF-8 and unregistered reports `"No actor registered…"` and skips the `CRITICAL "Failed to resolve actor"` log).
