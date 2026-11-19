# Actor key ownership: one state machine per actor key

Brainstorm, 2026-11-19, against `jochenmanz/dapr-php-sdk@520e7c1` (the approved head of
`fix/actor-state-and-hosted-identity`, merged into `main` unchanged through PR #13). Nothing here is agreed. Every
decision is marked **proposed** or **rejected**. The user decides the [open decisions](#open-decisions-for-the-user).

Evidence base: [011 spec](../011-hosted-actor-identity/spec.md) and its tickets
[011/01](../011-hosted-actor-identity/tickets/01-use-registered-cache-identity.md) and
[011/02](../011-hosted-actor-identity/tickets/02-initialize-hosted-actor-helpers.md), plus
[ActorRuntime](../../../src/Actors/ActorRuntime.php) and `src/Actors/Internal/` at `520e7c1`.

## Problem

Work item 011 needed about ten review rounds and 28 findings (011-R1 to 011-R28) before approval. Most of the findings
were one defect, found again on a new schedule. Code the runtime does not control can suspend the current Fiber. That
code includes the object factory, the cache, `onActivation()`/`onDeactivation()`, the logger, `getId()`/`getType()`,
the sidecar transport and `resolveActor()`/`deactivateActor()` overrides. The runtime runs that code between a check
and the change that depends on the check.

Each repair added a record or a recheck. At `520e7c1`, one actor key is described by up to four maps in
`ActorRuntime` (`activeActors`, `activating`, `evicting`, `pendingDeactivations`), two per-instance, per-Fiber scope
registries (`turns`, `HelperReferences`) and six internal record types. Their consistency is maintained by hand in a
786-line class that carries three lint suppressions for complexity.

This document asks which design would have made those findings impossible, or at least obvious, by construction. It
proposes one and plans a migration to it.

## Root-cause analysis

The 28 findings fall into six classes. Some findings belong to more than one class, and some recur across rounds:
R1 was repaired in four rounds, R18 and R19 in three.

### A. A check and the change it guards are separated by a suspension point

| Findings | Pattern at the time of the finding |
|---|---|
| R1 (rounds 2 to 4) | The vacant-key check ran before `onDeactivation()`, and the hook could activate the key meanwhile. |
| R14 | An activation was found idle, then a turn entered it while the hook waited, and the cleanup dropped it. |
| R15 | Turn C was admitted while turn B's outermost commit waited on the sidecar. C's write was lost. |
| R21 | The key was unrecorded while the factory and `onActivation()` ran, so a second activation was admitted. |
| R24 | A deactivation saw the key held and returned. The activation then failed, leaving a stale cache. |
| R26 | The owner lookup found nothing, `getId()`/`getType()` suspended, and an activation took the instance. |
| R17, R22, R28 | A finalizer cleared a key that a sibling had already cleared, or a replacement had taken. |

**Missing property:** decisions and their effects are not one synchronous transition. The runtime reads state, calls
code that may suspend, then acts on what it read before. Each repair moved one read after one suspension point, and the
next review found another suspension point.

### B. The lifecycle of one key is spread over several records

| Findings | Pattern |
|---|---|
| R17, R22 | Two operations owned "clearing" for one key. A boolean marker was released by whichever ended first. |
| R18 (round 1) | A retiring activation was missing from the owner lookup, so the declared-type fallback ran. |
| R21 | "Activating" was not a state of any record. |
| R24 | A deactivation and an activation reservation had to hand a clearing duty to each other. |
| R28 | A pending-deactivation claim had to survive a clearing that failed. |

**Missing property:** one record per key whose state is the single source of truth. `Vacant`, `Activating`, `Active`,
committing and `Clearing` should be values of one variable. Instead they were memberships in four maps, and each pair
of maps needed a rule about how the maps interact.

### C. The public API addresses an instance, and the runtime maps it back to a key

| Findings | Pattern |
|---|---|
| R1 | `deactivateActor($actor)` derived the identity from `getType()`/`getId()` instead of from the activation. |
| R5, R13 | The deactivate callback's exact reference (`007`, not `7`) had to reach an overridden `deactivateActor()`. |
| R6, R8, R9 | Helpers on an instance reused across aliases had to address the turn running in the current Fiber. |
| R10 | `deactivateActor($actor)` in a turn on a reused instance had to pick that turn's activation. |
| R18 (rounds 2 and 3) | Several activations held one instance, and `$actorType` had to pick exactly one of them. |
| R26 | The declared-type fallback read the instance's own getters, which can suspend. |

**Missing property:** every operation is addressed by key, and an instance belongs to at most one live key. The
`ObjectFactory` may hand one instance to several keys, so the map from instance to key is a relation, not a function.
The design compensated with ambient per-instance, per-Fiber scopes: `ReferenceScope` for turns, the addressed
callback reference and the helpers. Every new path had to enter the right scope in the right order.

### D. Outcomes are signalled by exception types that cross user code

| Findings | Pattern |
|---|---|
| R19 (three rounds) | Any `ActorBusy` was treated as the runtime's own admission refusal, including one raised by a nested call, by `onActivation()`, by an override or by the logger. |
| R11, R25 | A `JsonException` from the key and a failure of the host's `ActorConfig` escaped as `500` instead of `404`. |
| R24 (logger) | A logger that threw while recording a failure replaced that failure. |
| Pre-existing gap | A `NotFound` that escapes a turn still answers `404`. |

**Missing property:** admission produces a value that is recorded on the request's own token before any user code
runs. Errors are mapped once, at the boundary, from that token. The `CallbackLoan` repair of R19 is this property,
reached in the third round.

### E. The lifecycle is stored as booleans and counters without guards

R20 (`ending` flag, then a turn count that could go negative) and R27 (nullable fields and booleans in the new
records). **Missing property:** the explicit-lifecycle rule in `AGENTS.md`, applied when the record is designed rather
than after review.

### F. Boundary contracts, helper setup and test hygiene

R2, R3, R7 (helper binding for factory-bound handlers and custom `init()`), R12 (registration validated before an
activation is reused), R4, R16, R23 (test isolation, a comment, a missing transition test). These are ordinary
contract or test findings. They are not concurrency defects, and a redesign removes only R12 and R23 structurally.

### What the classes have in common

Classes A to C are one design gap: **no single owner per key**. A key's state was distributed, read before
suspension and changed after it, and addressed through an instance that can map to several keys. Class D is the same
gap at the HTTP boundary: the owner of the admission decision did not hand the decision to the caller as a value.

## Proposed design: a key ledger

**Proposed.** The per-key state of `ActorRuntime` moves into one internal `KeyLedger`. It holds exactly one slot per
non-vacant actor key. The ledger is a pure state machine: it has no dependencies, calls no user code, does no I/O and
does not log, so it cannot suspend. `ActorRuntime` becomes the shell. It runs user code and other effects between
ledger transitions, and every effect is bracketed by a transition that issues a ticket and a transition that consumes
it.

Four decisions shape the design:

1. **Exclusive and shared phases.** A slot is either shared by turns (`Active`) or held exclusively by one operation:
   activation, settling (commit or rollback), cache clearing, or the deactivation of an instance the runtime does not
   hold. A request that finds the key exclusively held is refused with `ActorBusy`, as at `520e7c1`. Nothing queues.
2. **Deactivation is always a turn.** `deactivateActor()` on a held instance enters a turn on its key, raises the
   key's retention to `Clear`, runs `onDeactivation()` and leaves the turn. The last turn to leave commits and then
   clears. Inside an enclosing turn, the clearing happens when that turn ends. Outside any turn, the internal turn is
   the last one, so the actor is dropped at once. One code path replaces the in-turn, idle and pending branches.
3. **One live key per instance** (open decision D1). An activation fails when the factory returns an instance that
   another live key holds. The map from instance to key becomes a function, and the ambient scopes disappear.
4. **Exit on every path.** A turn leaves its slot in `finally`, also when its Fiber is destroyed. A clearing that fails
   or cannot run marks the key dirty, and the next activation clears the cache before it reads it.

### Key lifecycle

```mermaid
stateDiagram-v2
    [*] --> Activating: admitTurn (vacant)
    Activating --> Active: activated (turns = 1)
    Activating --> [*]: activationFailed
    Active --> Active: admitTurn / leaveTurn (not last) / raise retention
    Active --> Settling: leaveTurn (last)
    Settling --> Active: committed, retention Keep (turns = 0)
    Settling --> Clearing: committed or rolled back, retention Clear
    Settling --> [*]: committed or rolled back, retention Drop or Poison
    Clearing --> [*]: cleared (dirty if it failed)
    [*] --> Evicting: beginDeactivation (instance not held, key vacant)
    Evicting --> [*]: evicted (dirty if it failed)
```

`[*]` is a vacant key, possibly marked dirty. `Active` with `turns = 0` is an idle activation.

Each slot is one of five readonly variants, replaced on every transition. A slot carries a `generation` that the
ledger draws from one counter, so a slot is never confused with a later slot of the same key.

| Variant | Holds | Shared or exclusive |
|---|---|---|
| `Activating` | reference, generation, `Actor\|Building`, `clearFirst` (the key was dirty) | exclusive |
| `Active` | reference, generation, instance, states, `turns`, `Retention` | shared by turns |
| `Settling` | reference, generation, instance, states, `Retention`, `Settle` (`Commit` or `RollBack`) | exclusive |
| `Clearing` | reference, generation, instance | exclusive; still holds the instance |
| `Evicting` | reference, generation, the instance the runtime does not hold | exclusive |

`Retention` replaces `ActivationPhase`'s turn-time cases and `cacheOwner`. It only rises within a generation:
`Keep < Drop < Clear < Poison`. A nested turn that failed raises it to `Drop`. A deactivation raises it to `Clear`. A
turn whose Fiber was destroyed raises it to `Poison`.

### Transition table

The caller passes its ticket. The ledger checks that the ticket is open and that its generation is the slot's current
generation. A stale or closed ticket is a programming error and throws `IllegalStateTransition`. Input from the
sidecar never reaches that branch: a request is refused with a `Busy` value instead.

| # | From | Event | Guard | To | Returned to the caller |
|---|---|---|---|---|---|
| T1 | vacant | `admitTurn(key, ref)` | | `Activating(g', Building, clearFirst = dirty)` | `ActivationTicket` |
| T2 | `Activating`, `Settling`, `Clearing`, `Evicting` | `admitTurn`, `enterTurnFor`, `beginDeactivation` | | unchanged | `Busy` (a value) |
| T3 | `Activating(Building)` | `hold(t, instance)` | no other slot holds the instance | `Activating(instance)`, instance indexed | `Held` |
| T3x | `Activating(Building)` | `hold(t, instance)` | another slot holds the instance | unchanged | `HeldElsewhere(ref)`: the shell fails the activation (D1) |
| T4 | `Activating` | `cleared(t)` | `clearFirst` | `Activating(clearFirst = false)`, dirty mark removed | |
| T5 | `Activating(instance)` | `activated(t, states)` | | `Active(turns = 1, Keep)` | `TurnTicket` |
| T6 | `Activating` | `activationFailed(t)` | | vacant (still dirty if T4 did not run), index entry removed | |
| T7 | `Active` | `admitTurn(key, ref)` | | `Active(turns + 1)` | `TurnTicket` |
| T8 | `Active` | `enterTurnFor(instance)` | the instance is this slot's | `Active(turns + 1)` | `TurnTicket` |
| T8n | any | `enterTurnFor(instance)` | no slot holds the instance | unchanged | `NotHeld` |
| T9 | `Active` | `raise(t, Clear)` | | `Active(retention ∨ Clear)` | `First` or `AlreadyRequested` (D3) |
| T10 | `Active` | `leaveTurn(t, Returned)` | `turns > 1` | `Active(turns - 1)` | `Shared` |
| T11 | `Active` | `leaveTurn(t, Threw)` | `turns > 1` | `Active(turns - 1, retention ∨ Drop)` | `Shared`; the shell rolls the states back, as at `520e7c1` |
| T12 | `Active` | `leaveTurn(t, how)` | `turns = 1` | `Settling(Commit if Returned and retention is not Poison, else RollBack)` | `SettleTicket` |
| T13 | `Active` | `leaveTurn(t, Unwound)` | `turns > 1` | `Active(turns - 1, Poison)` | nothing; no effects run during an unwind |
| T14 | `Active` | `leaveTurn(t, Unwound)` | `turns = 1` | vacant, dirty | nothing |
| T15 | `Settling(Commit)` | `committed(t)` | retention `Keep` | `Active(turns = 0, Keep)` | `Kept` |
| T16 | `Settling(Commit)` | `committed(t)` | retention `Drop` | vacant | `Dropped` |
| T17 | `Settling(Commit)` | `committed(t)` | retention `Clear` | `Clearing` | `ClearTicket` |
| T18 | `Settling(Commit)` | `commitFailed(t)` | | `Settling(RollBack, retention ∨ Drop)` | `SettleTicket` |
| T19 | `Settling(RollBack)` | `rolledBack(t, ok)` | retention `Drop` or `Clear` | `Clearing` if `Clear`; otherwise vacant, dirty if not `ok` | `ClearTicket` or `Dropped` |
| T20 | `Settling(RollBack)` | `rolledBack(t, ok)` | retention `Poison` | vacant, dirty | `Poisoned`: the last turn's call fails even if its loan returned (D6) |
| T21 | `Clearing` | `cleared(t, ok)` | | vacant, dirty if not `ok`, index entry removed | |
| T22 | vacant | `beginDeactivation(instance, ref)` | no slot holds the instance | `Evicting(instance)` | `EvictTicket` |
| T23 | `Active` (another instance) | `beginDeactivation(instance, ref)` | no slot holds the instance | unchanged | `LiveElsewhere`: the hook runs, nothing is cleared, a warning is logged |
| T24 | any | `beginDeactivation(instance, ref)` | a slot holds the instance | as T8 or T2 for that slot | `TurnTicket` or `Busy`: the held path |
| T25 | `Evicting` | `evicted(t, ok)` | | vacant, dirty if not `ok` | |

Two transitions are deliberately absent. `Committing → Ending` (R23) is gone because a deactivation cannot arrive
during `Settling`: it is a turn, and turns are refused there. A deactivation cannot "defer to a reservation" (R24)
because `Activating` and `Evicting` exclude each other.

### Invariants

The ledger checks I1 to I6 itself. The shell maintains I7 to I9, and the schedule explorer checks them.

- **I1 One slot per key.** A key has at most one slot, in exactly one variant.
- **I2 One key per instance.** The instance index is a function from instance to slot. It changes only in T3, T6, T14,
  T16, T19, T20 and T21, in the same transition as the slot. `Evicting` does not index the instance it deactivates:
  the runtime does not hold that instance.
- **I3 Turn accounting.** `Active.turns` equals the number of open `TurnTicket`s of that generation. A turn is admitted
  only in `Active`.
- **I4 Effect ownership.** Each generation has at most one commit or rollback (by the `SettleTicket` holder) and at
  most one clearing (by the `ClearTicket` or `EvictTicket` holder). After a slot left a generation, no ticket of that
  generation is accepted.
- **I5 Cache exclusivity.** The cache of a key is cleared only while that key is `Activating` (`clearFirst`),
  `Clearing` or `Evicting`, all exclusive. No clearing can remove what a later generation wrote, which covers R17, R22,
  R24 and R28.
- **I6 Purity.** Ledger transitions call no user code, no logger and no I/O. The ledger's constructor takes no
  arguments, and a unit test asserts that.
- **I7 No stale reads.** The shell uses no value read from the ledger after a suspension point. It keeps only tickets,
  and the next transition re-reads.
- **I8 Exit on every path.** Every ticket is closed on return, throw and Fiber destruction.
- **I9 Attribution.** A refusal or a lookup failure that the HTTP response reports is recorded on the callback's own
  token inside the transition that decided it.

### Suspension points

Every seam where user code runs, the slot variant it runs in, and what a concurrent request on the same key gets:

| Seam | Runs while | A concurrent request on the key |
|---|---|---|
| `ActorConfig::getActorClass()` | before any transition; the ledger is not read yet | not affected |
| `getId()`, `getType()` (instance not held) | between T8n and T22/T24; nothing is held | T22/T24 re-read the index (R26) |
| `ObjectFactory::make()` for states, caches and the actor; cache constructors and reads; `resolveStates()` debug log | `Activating` | `Busy` |
| `clearActor()` for a dirty key | `Activating` (T4) | `Busy` |
| `ActorTrait::init()` from helper setup | `Activating` | `Busy` |
| `onActivation()` and the helper calls it makes | `Activating` | `Busy`; a call to its own key fails the activation (`404`), as decided for R21 |
| the loan: methods, `remind()`, timers, the deactivate callback, a `deactivateActor()` override | `Active`, own turn open | turns nest; deactivations nest |
| `onDeactivation()` of a held instance | `Active`, own turn open, retention `Clear` | turns nest; the slot retires after the last one leaves |
| `onDeactivation()` of an instance the runtime does not hold | `Evicting` | `Busy` (D4) |
| commit through the sidecar transport | `Settling` | `Busy` (R15) |
| rollback (`ActorState::rollBack()`, cache reset) | `Settling`, or `Active` after a nested failure (T11) | `Busy`, or turns nest |
| `clearActor()` | `Clearing` or `Evicting` | `Busy` |
| logger, for diagnostics | after the transition that decided the outcome | never changes the outcome (D8) |
| `resolveActor()` and `deactivateActor()` override code | before or after the base call; no ticket is held | not affected |

The rule that replaces the per-schedule repairs:

> User code runs only while the operation holds a ticket, or before its first transition. After each suspension
> point, the operation calls exactly one transition with that ticket and acts only on what that transition returns.

A reviewer checks this rule by reading the shell, one method per operation, rather than by enumerating schedules.

### Asynchronous user code

- **Reentrancy and nested turns.** As at `520e7c1`, a turn that begins while others run on the same slot nests,
  whatever Fiber it runs in. A reentrant call from Dapr arrives as its own request, usually in its own Fiber. The turn
  that leaves last settles, whichever one began first. The decision that every concurrent turn nests is unchanged.
  Keying admission on the reentrancy ID is a possible refinement, described under the alternatives.
- **Fiber interleaving.** Exclusive phases refuse other requests. In `Active`, interleaved turns change only `turns`
  and `retention`, and both changes are synchronous. Because `retention` only rises, no interleaving can lower it.
- **A factory that reuses one instance.** Sequential reuse stays allowed: an instance whose slot has gone vacant can
  be handed to the next activation, which rewrites the trait's `reference`. Concurrent reuse across live keys fails the
  second activation (T3x, D1). The activation answers `404`, and the runtime logs a critical record that names both
  keys. A reused instance already shared its first activation's state objects (see the R1 regression note in the 011
  spec), so a reusing factory was never correct for state.
- **Destroyed Fibers.** Observed in the [Fiber prototypes](#prototypes) on 2026-11-19 with PHP 8.5.12.
  A suspended Fiber that is destroyed (by `unset`, by garbage collection or at script end)
  is unwound. `finally` blocks and destructors run, `catch (Throwable)` does not, and `Fiber::suspend()` during the
  unwind throws `FiberError: Cannot suspend in a force-closed fiber`. At `520e7c1`, `resolveActor()` leaves a turn
  only in `catch` and after the `try`, so a destroyed turn never leaves. That confirms the gap the 011 spec recorded by
  inspection. The design leaves in `finally` with a completion flag. An unwinding exit runs only ledger transitions
  (T13, T14), never effects that may suspend. The key is marked dirty instead of being cleared.

### Sketches

Not code to copy. The names show the shape.

```php
namespace Dapr\Actors\Internal;

/** Pure: no constructor arguments, no user code, no I/O, no logging. Each public method is one transition. */
final class KeyLedger
{
    /** @var array<string, Activating|Active|Settling|Clearing|Evicting> */
    private array $slots = [];
    /** @var WeakMap<Actor, string> I2: the key of the slot that holds an instance */
    private WeakMap $holders;
    /** @var array<string, true> Vacant keys whose cache must be cleared before the next activation reads it */
    private array $dirty = [];
    private int $generations = 0;

    public function admitTurn(string $key, ActorReference $reference): ActivationTicket|TurnTicket|Busy;
    public function hold(ActivationTicket $ticket, Actor $instance): Held|HeldElsewhere;
    public function cleared(ActivationTicket|ClearTicket|EvictTicket $ticket, bool $ok): void;
    public function activated(ActivationTicket $ticket, array $states): TurnTicket;
    public function activationFailed(ActivationTicket $ticket): void;
    public function enterTurnFor(Actor $instance): TurnTicket|Busy|NotHeld;
    public function raise(TurnTicket $ticket, Retention $to): Raised;           // First | AlreadyRequested
    public function leaveTurn(TurnTicket $ticket, TurnExit $exit): Shared|SettleTicket|Unwound;
    public function committed(SettleTicket $ticket): Kept|Dropped|ClearTicket;
    public function commitFailed(SettleTicket $ticket): SettleTicket;           // now RollBack
    public function rolledBack(SettleTicket $ticket, bool $ok): Dropped|ClearTicket|Poisoned;
    public function beginDeactivation(Actor $instance, string $key, ActorReference $reference): EvictTicket|LiveElsewhere|TurnTicket|Busy;
    public function slotOf(Actor $instance): ?ActorReference;                   // for tests and diagnostics
}

enum Retention { case Keep; case Drop; case Clear; case Poison; public function raise(self $to): self; }
enum TurnExit { case Returned; case Threw; case Unwound; }

/** Carries generation and key; the ledger closes it on its final transition. A closed ticket is refused (R20). */
final class TurnTicket { public function __construct(public readonly string $key, public readonly int $generation) {} }
```

The shell's turn, outlined:

```php
public function resolveActor(ActorReference $reference, callable $loan): mixed
{
    $key = $this->inboundKey($reference);                 // R11: NotFound before anything
    $class = $this->registeredClass($reference);          // R12, R25: validated before every admission
    $admission = $this->ledger->admitTurn($key, $reference);
    $turn = match (true) {
        $admission instanceof Busy => throw $this->refused($reference, $loan),   // I9: recorded on the loan
        $admission instanceof ActivationTicket => $this->activate($class, $admission),
        default => $admission,
    };

    return $this->runTurn($turn, $loan);                  // leaves in finally; Unwound if the Fiber died
}

public function deactivateActor(Actor $actor, ?string $actorType = null): void
{
    $turn = $this->ledger->enterTurnFor($actor);
    if ($turn instanceof NotHeld) {
        $turn = $this->deactivateUnheld($actor, $actorType); // getters, then beginDeactivation (T22 to T24)
    }
    if ($turn instanceof TurnTicket) {
        $this->runTurn($turn, fn(Actor $a) => $this->ledger->raise($turn, Retention::Clear) === Raised::First
            ? $a->onDeactivation() : null);
    }
}
```

`Busy` is a value inside the ledger. The shell turns it into `ActorBusy` at the public boundary.

### Public API and compatibility

| Surface | At `520e7c1` | Proposed |
|---|---|---|
| `resolveActor(ActorReference, callable): mixed` | public, overridable | unchanged |
| `deactivateActor(Actor, ?string $actorType = null): void` | public, overridable; the callback calls it | unchanged signature, and still called by the callback. `$actorType` matters only for an instance the runtime does not hold. `IllegalStateTransition` for ambiguous owners can no longer occur under D1. |
| `deactivateAddressed(ActorReference, Actor)` | public, `final`, `@internal` | removed: the callback's own turn is on the addressed key, and its instance has no other key |
| `doMethod()` | public | unchanged |
| constructor (four or five arguments) | public | unchanged |
| `ActorBusy` | thrown before anything ran; `503` only for the callback's own refusal | unchanged meaning. More schedules refuse (D4); none that succeeded at `520e7c1` in a sidecar-driven order. |
| `NotFound` mapping | key, registration and activation failures answer `404`, and so does any `NotFound` from a turn | the first three unchanged; a `NotFound` from a turn answers `500` (D7) |
| `ObjectFactory` | interface unchanged | interface unchanged. The documented contract adds: return an instance that no live activation holds (D1). |
| `CacheInterface` | unchanged | unchanged. `clearActor()` can also run at the start of an activation, for a dirty key. |
| `ActorTrait` | `getActorReference()` reads `HelperReferences` | reads `$this->reference`, which the runtime writes at activation. The helper setup rules for R2, R3 and R7 are unchanged. |
| Framework bridges | autowire `ActorRuntime` and `ActorHandler` | unchanged |
| Internal types | `ActorActivation`, `ActivationPhase`, `ActivationReservation`, `PendingDeactivation`, `PendingClearing`, `ReservedCache`, `ReservedInstance`, `ReferenceScope`, `HelperReferences` | replaced by `KeyLedger`, the five slot variants, `Retention` and the tickets. `CallbackLoan` stays and becomes `CallbackOutcome` (D7). |

## Finding-by-finding mapping

Legend:

- **Prevented:** the design makes the defect impossible by construction. The named invariant or transition is the
  reason.
- **Changed:** the decided behavior changes, and the open decision is named.
- **Rule:** a specific rule or test is still needed.

| Finding | Disposition | How |
|---|---|---|
| R1 identity of a held instance | Prevented | I2: the instance index gives the slot's inbound reference. `getId()` is never used for a held instance. |
| R1 instance not held, key live with another instance | Rule | Decided at the start (T23): the hook runs, nothing is cleared, and a warning is logged. |
| R1 activation started during an unheld instance's hook | Changed (D4) | `Evicting` is exclusive, so that activation is refused with `503` instead of being kept. |
| R2 handler bound by the factory is kept | Rule | Helper setup is unchanged. |
| R3 custom `init()` is not called | Rule | Unchanged. |
| R4 test cache directories | Rule (tests) | Explorer fixtures own their directories. |
| R5 the callback goes through an override and keeps the addressed ID | Prevented (D1) | The callback's turn is on the addressed key, and the instance maps to that key only. No ambient scope. |
| R6 helpers of a reused instance | Prevented (D1) | Concurrent reuse is refused. The `reference` written at activation is the only reference. |
| R7 documentation of four-argument construction | Rule (docs) | Unchanged. |
| R8 helpers during `onDeactivation()` | Prevented for held instances (D1). Rule for unheld instances: helpers keep the last reference written; the runtime does not rewrite it for `Evicting`. | |
| R9 a clone shares the helper scope | Prevented | No scope registry exists. |
| R10 `deactivateActor()` in a turn on a reused instance | Prevented (D1) | Deactivation as a turn, plus I2. |
| R11 ID that is not valid UTF-8 | Rule | The boundary encodes the key before any transition. The ledger only accepts encoded keys. |
| R12 registration bypassed on reuse | Prevented | There is one admission path, and validation precedes `admitTurn` on it. |
| R13 addressed reference against a nested turn | Prevented (D1) | No ambient scopes. Each instance has one key. |
| R14 turn during an idle deactivation's hook | Prevented, same decision | The deactivation is a turn, the second turn nests, and the slot settles once, after the last one leaves. |
| R15 turn during the outermost commit | Prevented | `Settling` is exclusive (T2). |
| R16 comment | n/a | |
| R17 two clearings of one activation | Prevented | I4: only the `ClearTicket` holder clears. Overlapping deactivations only raise retention. |
| R18 retiring owner missing; ambiguous owners; a type that picks none | Prevented | `Clearing` keeps the instance in the index until T21. Ambiguity cannot arise under D1. |
| R19 `503` attribution | Prevented for the runtime's own admission | Admission is pure, and the refusal is recorded on the loan inside T2 (I9). No logger or hook runs inside it. An override that wraps the loan still gets `500`: rule unchanged. |
| R20 `ending` flag and negative count | Prevented | Turn tickets close once (I3), and the variant is an enum. |
| R21 second activation during `onActivation()`; instance without an owner | Prevented | `Activating` is exclusive (T2), and the instance is indexed at T3. |
| R22 double clearing of an unheld instance | Prevented | `Evicting` is exclusive (I5). |
| R23 untested `Committing → Ending` | Prevented | The transition no longer exists. Model tests cover the whole table. |
| R24 deferral to a reservation; logger ordering | Prevented / Changed (D4, D8) | No deferral: `Activating` and `Evicting` exclude each other. Logging runs only after transitions. |
| R25 `ActorConfig` throws | Rule | Boundary mapping before admission, unchanged. |
| R26 getters suspend before the fallback | Prevented | T22 to T24 re-read the index inside the transition (I7). |
| R27 nullable fields and booleans | Prevented | Readonly variants and enums from the start. |
| R28 a failed clearing while another deactivation waits | Prevented / Changed (D3, D5) | No second deactivation clears. A failed clearing marks the key dirty. |

Count: 17 findings prevented outright (R5, R6, R9, R10 and R13 under D1). R1 and R8 are partly prevented, partly
handled by a rule. R1, R24 and R28 change a decided behavior. Eight need a rule or are not concurrency defects (R2,
R3, R4, R7, R11, R16, R25, and R19's override case).

## Alternatives considered

### 1. The current incremental design (at `520e7c1`)

Four per-key maps, three ownership records, two scope registries and rechecks after each suspension point.

- Works today. It is approved and green: 1,290 unit tests, 38 integration tests and native smoke runs.
- Drawback: correctness rests on pairwise rules between records ("every clearing claims the pending deactivations
  first", "a finalizer defers to a reservation"). Each new path must honor all of them, and a reviewer has to reason
  about every pair of records under every interleaving. Three review rounds (round 3, fresh rounds 1 and 2) found that
  an earlier repair did not hold on every schedule or path.
- Drawback: the tests pin schedules, not properties. The 77 cases in `HostedActorIdentityTest` describe specific
  resume orders, and a new path needs new orders.
- Drawback: three complexity lint suppressions on `ActorRuntime`, and the class is the largest in `src/Actors`.
- **Rejected** as the long-term design. It is the safe baseline to migrate from.

### 2. A per-key mutex with a wait queue

Serialize every operation on a key: wait instead of refusing.

- Benefit: no `503` for transient contention.
- Drawback: a synchronous PHP call cannot wait for a Fiber that its host runs. Waiting needs an event loop (Revolt or
  AMPHP) as a runtime dependency, or the runtime's own scheduler. The SDK has neither, and FPM hosts gain nothing.
- Drawback: reentrancy deadlocks. A nested reentrant turn would wait for the outer turn that waits for it. Avoiding
  that needs ownership by call chain. Fibers do not expose a parent, so the chain would have to come from the Dapr
  reentrancy ID (`ReentrancyTokenContext`), which direct app calls such as `deactivateActor()` do not carry.
- Drawback: a queue holds requests whose HTTP clients may time out, which adds cancellation as a new failure mode.
- **Rejected.** A *try-lock* variant (refuse instead of wait) is what the recommended design does for its exclusive
  phases. Keying shared admission on the reentrancy ID is a possible later refinement: independent concurrent turns
  would get `503`. It is not proposed now, because the sidecar already serializes non-reentrant calls and R14's
  decision would change.

### 3. The recommended design: key ledger, deactivation as a turn, one live key per instance

- Benefit: classes A to C and E become structural. One table and nine invariants replace pairwise rules. The ledger is
  model-checkable without Fibers.
- Benefit: removes about nine internal types, both scope registries, `deactivateAddressed()` and the per-instance
  turn scope. Expected size: about 250 lines for the ledger and variants, and about 350 lines for the shell, against
  786 lines plus about 550 lines of the types it removes in `Internal/` today. The new sizes are estimates.
- Drawback: behavior changes D1 to D5 (see below). The largest is D1 for factories that reuse instances across live
  keys.
- Drawback: more `503`s in schedules that 011 let succeed: an activation during an unheld instance's hook, and a
  direct deactivation racing an activation.
- Drawback: the migration touches the most-reviewed code in the SDK. That code needs its own review rounds, mitigated
  by the explorer in slice 0.
- **Proposed.**

### 3b. The key ledger without D1

If the user keeps concurrent instance reuse: the ledger, deactivation as a turn and exit on every path still apply.
The instance index becomes a relation again, and `deactivateActor($actor)` needs the innermost turn frame of the
current Fiber.

- Benefit: preserves reuse.
- Drawback: one per-Fiber frame stack (instance and slot) replaces the two per-instance registries. R5, R6, R10, R13
  and R18 then need rules again, the ambiguous-owner `IllegalStateTransition` stays, and the clone hazard returns if
  frames are stored on the instance.
- **Proposed as the fallback** if D1 is rejected.

### 4. An actor per Fiber, with a mailbox

Each activation owns a Fiber that runs a message loop, as Akka or Orleans grains do.

- Benefit: turn-based access by construction.
- Drawback: needs an event loop and changes the hosting model. Reentrancy must interleave messages, and synchronous
  request handlers have to hand off to it.
- **Rejected.** Out of proportion for an SDK whose default host is FPM.

### 5. No in-process activation cache

Build the actor per call, and skip the runtime's map.

- Benefit: no shared state.
- Drawback: breaks the documented activation-local fields and `onActivation()` once per activation in long-lived
  workers, and costs a factory and cache build per call.
- **Rejected.** It could become an opt-in mode later.

### 6. Trust the sidecar's turn guarantee

Treat same-key interleavings that the sidecar would not send as programming errors.

- Drawback: reentrant calls do overlap. Direct `deactivateActor()` calls, timers created in-process and a factory
  that shares instances across keys all race outside the sidecar's lock.
- **Rejected** as the basis. It is useful for prioritizing: the sidecar-reachable schedules are a subset of what the
  explorer checks.

## Verification strategy

Two layers, which would have found the class A to C findings before review.

### Layer 1: model-based tests of the pure ledger

The ledger has no dependencies, so its tests are plain PHPUnit with no Fibers and no mocks.

- Enumerate every event sequence up to length 8 over two keys, two instances and the events of the transition table.
  Feed each sequence to the ledger. Sequences outside the table are refused (`Busy`, `NotHeld`) or throw
  `IllegalStateTransition` for misuse with a ticket.
- After each step, assert I1 to I6 against an independent reference model: a small array-based simulation written
  from the table, not from the ledger's code.
- Assert that every reachable state has a path back to vacant or idle, so no slot can stick.
- Cost: seconds. It catches R20, R23 and R27 directly, and it catches any transition that forgets the instance index
  (R18) or lets a clearing run outside an exclusive phase (R17, R22).

### Layer 2: a deterministic Fiber schedule explorer for the shell

Test infrastructure, under `tests/Mocks/`:

```php
final class ScheduleExplorer
{
    /**
     * Runs $scenario once per schedule: each call to Seams::point() inside a Fiber suspends it, and the explorer
     * chooses which Fiber resumes next (depth-first over choices, preemption bound $bound, replay from scratch).
     *
     * @param Closure(Seams): list<Closure(): mixed> $scenario  operations, one Fiber each
     * @param Closure(World): void $properties                  asserts P1 to P9 at quiescence and after each step
     */
    public function explore(Closure $scenario, Closure $properties, int $bound = 2): Report;
}
```

The seam doubles cover every row of the suspension-point table. Each double calls `Seams::point('factory')` and so on,
then behaves normally, throws, or fails as the scenario says: factory, cache (`reset`, `clearActor`, reads),
`onActivation`, `onDeactivation`, getters, transport (commit, timers), logger and the runtime overrides. Fiber
destruction is a scheduler choice too: drop a suspended Fiber.

Scenarios are small compositions of operations on one or two keys: turn, nested turn, deactivate callback, direct
deactivation in and outside a turn, deactivation of an instance the runtime does not hold, and a factory that reuses
or clones an instance. Properties:

- **P1 No lost write.** Every turn that returned success had its writes in a commit that the sidecar accepted. (R15)
- **P2 One clearing.** Each generation that requested a clearing has it attempted exactly once. (R17, R22, R28)
- **P3 Replacement integrity.** Cache files written by generation g + 1 are never removed by an operation of
  generation g. (R1, R17, R24)
- **P4 Refusal purity.** An `ActorBusy` or `503` left no sidecar request, ran no hook, and changed no cache.
- **P5 Attribution.** `503` only for the callback's own admission refusal. `404` only for its own key, registration
  or activation failure. Otherwise `500` or `200`. (R11, R19, R25)
- **P6 Quiescence.** When every Fiber has ended or been destroyed, every slot is vacant or idle, and no ticket is
  open. (the destroyed Fiber gap)
- **P7 Addressing.** Every helper request and every clearing addresses the reference of the generation it belongs to.
  (R1, R5, R6, R8, R10, R13)
- **P8 Hook accounting.** `onActivation()` runs once per generation. `onDeactivation()` runs at most once per
  generation under D3. (R14, R21)
- **P9 No internal error escapes.** No `IllegalStateTransition` reaches a caller from sidecar-driven input.

Why this would have found the 011 findings early: every class A finding is one or two preemptions at a seam. R15 is
"preempt the commit, start a turn". R26 is "preempt `getType()`, run an activation". R24 is "preempt the hook, start
an activation, fail it". With a bound of 2, the scenarios above should stay in the low thousands of schedules each
(an estimate, to be measured in S0), which is cheap because each run is in-process. The explorer can run against `520e7c1` first (slice 0), so P1 to P9 are established
on the current code before anything moves.

Mutation checks on the table remain useful. Delete one guard, and a property must fail.

## Spec-level lessons

What the 011 spec should have stated before the first ticket:

1. **The concurrency model.** Which hosts are supported (per-request FPM, where nothing persists, and long-lived
   Fiber hosts), what the sidecar guarantees (turn-based access per actor ID, reentrancy by chain), and what it does
   not (in-process direct calls, factories that share instances, Fiber destruction). 011 began as "carry the identity
   through activation". Making helpers usable in `onActivation()` (011/02) made suspension inside activation reachable
   through a documented path (R21). That is when the spec's scope changed, and nobody said so.
2. **The list of suspension points.** Every seam that can run user code, as the table above lists. Most reviewer
   findings were a new row of that table.
3. **The per-key lifecycle and its invariants**, as a table, with "who may run effect X for generation g". R17 to R28
   were each a missing cell.
4. **The contention policy.** Refuse, queue or nest, decided once. 011 decided "refuse" at R15, in renewed review round 2, the
   seventh round.
5. **The identity model.** The key, not the instance, is the identity. The instance-reuse policy belongs here too.
   Five findings (R5, R6, R9, R10, R13) came from supporting reuse that the spec never chose to support.
6. **An error-mapping table.** Which failure, raised where, answers which status. R19 needed three rounds because the
   attribution rule was derived after each counterexample.
7. **Exit paths.** Return, throw, Fiber destruction, and a logger or cache that fails while recording a failure.
8. **The verification method.** Property checks over generated schedules, not hand-picked schedules. Hand-picked
   schedules prove that one repair works and say nothing about the next schedule.
9. **A stop rule for the process.** When two consecutive review rounds find a defect of the same class, stop
   repairing and redesign. That point came around round 3 (R5, R6 under Fibers).

## Migration plan

Ordered slices. Each one is independently reviewable and keeps the full suite green, except the tests that the slice
names as changed by an agreed decision.

**Must not change in any slice:** the public signatures in the API table; `ActorBusy` meaning "refused before
anything ran"; `503` only for the callback's own refusal; nested turns and the commit by the last turn to leave; cache
clearing after the final commit; registration validated before every admission; `404` for an invalid key, an
unregistered type and a failed activation; the helper setup rules (R2, R3, R7); the framework wiring; proxies;
`ObjectFactory` and `CacheInterface`.

| Slice | Outcome | Risk | Test carry-over |
|---|---|---|---|
| S0 | The schedule explorer, seam doubles and properties P1 to P9 run against `520e7c1`. Properties that 011 decided differently from this design (D1 to D5) are parameterized. | Low; tests only. The risk is nondeterminism in the harness: use fixed IDs, no clocks, and replay from scratch. | Adds tests. Tag each `HostedActorIdentityTest` case with the property it protects. |
| S1 | `KeyLedger`, the slot variants, `Retention` and the tickets, with model-based tests. Not wired. | Low. | Adds tests. |
| S2 | `ActorRuntime` runs on the ledger: admission, activation, turns, settling, clearing, deactivation as a turn, and `Evicting` for instances the runtime does not hold. Removes `activeActors`, `activating`, `evicting`, `pendingDeactivations`, `ActorActivation`, `ActivationPhase`, `ActivationReservation`, `PendingDeactivation`, `PendingClearing`, `ReservedCache` and `ReservedInstance`. Applies D2, D3 and D4. Instance reuse still works through the existing scopes. | High: the core path. Mitigated by S0 and S1, and by reviewing against the table. | `ActorLifecycleTest`: all 13 cases unchanged. `ActorActivationTest`: replaced by ledger tests (a closed ticket is refused). `ActorRuntimeRecordsTest`: the reservation and pending cases are deleted with their types; the `CallbackLoan` case stays. `HostedActorIdentityTest`: see below. |
| S3 | D1: concurrent instance reuse fails the activation. Removes the `turns` registry, `ReferenceScope`, `HelperReferences` and `deactivateAddressed()`. `ActorTrait::getActorReference()` returns `reference`. | Medium: a behavior break for factories that reuse instances, with a clear error. If D1 is rejected, this slice becomes 3b's per-Fiber frame stack instead. | `ReferenceScopeTest` is deleted. Reuse cases are rewritten (see below). |
| S4 | Exit on every path: leave in `finally`; the `Unwound` exit; dirty keys and clearing before activation; D5 and D6. | Medium. | New explorer properties P6 and P2 with Fiber destruction. The two eviction-failure cases change under D5. |
| S5 | Outcome attribution: `CallbackLoan` becomes `CallbackOutcome` (refused, not found, ran); D7 and D8. | Low to medium: the status codes of errors that escape turns change. | The `CallbackLoan` records case is extended. A nested `NotFound` case is added (`500`). |
| S6 | Documentation: the lifecycle section of `docs/actors.md` is rewritten from the table, `ObjectFactory` gets the D1 contract, and the explicit-lifecycles list in `AGENTS.md` changes. A spec for the new work item references this brainstorm. | Low. | n/a |

### `HostedActorIdentityTest` (77 cases at `520e7c1`), by group

- **Unchanged in expectation.** Alias and ID routing for callbacks and direct calls, the factory-bound handler, custom
  `init()`, a four-argument runtime, helpers before activation, a withdrawn alias, invalid UTF-8, a `JsonException`
  from a turn, a failing configuration lookup, the `503` and `500` attribution cases, the commit and refusal cases for
  R15 and R21, and `testADeactivationAddressesTheActivationThatTookTheInstanceWhileItsTypeWasAskedFor` (R26: the
  unheld instance is not concurrently reused, so D1 allows it).
- **Changed by D1 (reuse).** `testHelpersOfAnInstanceTheFactoryReusesAddressTheTurnTheyRunIn`,
  `testATurnResumedInItsFiberAddressesItsOwnAliasWhileAnotherTurnOnTheInstanceWaits`,
  `testHelpersAddressTheEnclosingTurnAgainAfterANestedTurnOnTheInstanceThrows`,
  `testDeactivatingTheIdleAliasOfAReusedInstanceScopesItsHelpersToThatAlias`,
  `testTheHelpersOfAnInstanceAndOfItsCloneEachAddressTheirOwnTurn` (the clone half stays valid),
  `testDeactivatingAReusedInstanceInATurnDeactivatesTheActivationOfThatTurn`,
  `testAnOverriddenDeactivateActorDeactivatesTheAddressedIdOfAnInstanceTheFactoryReuses`,
  `testOverlappingDeactivateCallbacksOnAReusedInstanceEachDeactivateTheIdTheyAddressed`,
  `testADeactivationInATurnThatTheDeactivateCallbackNestsDeactivatesTheActivationOfThatTurn`,
  `testAnUnnamedDeactivationOfAnInstanceThatSeveralActivationsHoldIsRefused`,
  `testADeactivationNamingATypeThatNoneOfTheInstancesActivationsHasIsRefused`,
  `testADeactivationThatOnActivationRequestsOnAReusedInstanceAddressesTheKeyBeingActivated`, and the shared-instance
  half of `testADeactivationOfAnInstanceWhileItIsActivatedIsRefused`. Each becomes "the second activation fails with
  `404` and names the holder", or the same scenario with distinct instances, where it still applies.
- **Changed by D4 (an unheld instance holds the key).** `testAnActivationThatAnUnownedInstanceStartsWhileDeactivatingIsKept`,
  `testAnActivationOfTheSameInstanceThatItsOwnDeactivationStartsIsKept`,
  `testADeactivationThatEndsWhileTheKeyActivatesLeavesTheCacheToThatActivation`,
  `testADeactivationThatEndsWhileAFailedActivationIsLoggedClearsTheCacheOnce`, and the deferral half of
  `testAFailedActivationClearsTheCacheLeftToItAndReportsItsFailureWhenTheLoggerThrows`. The logger half stays.
- **Changed by D3 and D5 (overlap and failed clearing).** `testOnlyOneOfTwoOverlappingDeactivationsClearsTheCacheOfTheActivation`,
  `testADeactivationWhoseHookReturnsAfterAnotherClearedTheActivationLeavesTheKeyAlone`,
  `testADeactivationOfAnUnheldInstanceLeavesTheKeyAloneOnceAnotherClearedIt`,
  `testAClearingThatFailsWhileAnotherDeactivationWaitsReportsEachFailureToItsOwnCaller`,
  `testAnEvictionThatFailsAfterTheCommitLeavesTheReplacementAlone` and
  `testAnEvictionThatFailsAfterTheDeactivateCallbackCommittedAnswers500`. Their resume orders encode the old
  mechanism: under the design, the second deactivation is a nested turn and does not finish separately. Keep the
  property each one asserts (one clearing, the replacement keeps its cache), and drop the schedule.
- **The R14 case** `testAnActivationThatATurnEntersWhileItsDeactivationWaitsIsDeactivatedAfterThatTurnCommits` keeps
  its expectations: the design reaches the same outcome through T7 and T12.

S0's tagging pass makes this list exact. The grouping above comes from test names and docblocks, and the names in the
D1 group come from a search for reuse and clone fixtures.

## Open decisions for the user

Each one has a proposed answer. The first five shape the design. D6 to D10 close the gaps that the 011 spec recorded
as pre-existing.

- **D1: concurrent instance reuse.** *Proposed:* an activation fails (`404`, logged critical, naming the holder) when
  the factory returns an instance that another live key holds. Sequential reuse stays allowed. *Alternative:* keep
  reuse (design 3b), at the cost of a per-Fiber frame stack and the ambiguity rules. *Evidence:* reuse already shares
  the first activation's state objects, so a reusing factory is wrong for state. The default and bridge factories
  (`ConstructorObjectFactory`, `PhpDiObjectFactory::make()`, Laravel `make()`) build fresh instances unless a host
  binds the actor class as a singleton.
- **D2: hook writes on a direct deactivation outside a turn.** *Proposed:* committed, as the deactivate callback does,
  because the deactivation is a turn. An empty transaction sends no request (`ActorHandler::saveActorStateAsync()`),
  so actors that write nothing see no change. At `520e7c1` those writes are discarded with the cache.
- **D3: the hook once per activation.** *Proposed:* `onDeactivation()` runs only for the first request that raises
  retention to `Clear`. Overlapping deactivations return without running it again. This resolves the pre-existing gap
  "the hook runs once per overlapping deactivation". *Alternative:* run it on every call, as the base did.
- **D4: an unheld instance's deactivation holds a vacant key.** *Proposed:* while its hook and clearing run, turns and
  activations of that key are refused with `503`. 011 decided instead that an activation started meanwhile is kept
  (R1) and that a failed one clears the cache left to it (R24). That decision needed the deferral and claim records.
- **D5: the clearing fails after a deactivating commit.** *Proposed:* the call succeeds, because the commit stands.
  The failure is logged, the key is marked dirty, and the next activation clears the cache before it reads it. This
  resolves the pre-existing gap where the sidecar may retry a committed call. *Alternative:* fail the call (`500`), as
  now. Then the dirty mark still protects the next activation.
- **D6: a destroyed Fiber.** *Proposed:* the turn leaves in `finally` (exit `Unwound`) and runs no effects. If other
  turns remain, the slot is poisoned: the last turn rolls back, drops the slot and fails its call, so no partial write
  is committed. If it was the last turn, the key is vacated and marked dirty. The prototype confirms the mechanics.
  *Alternative:* attempt the rollback during the unwind and catch `FiberError`. That is less predictable, because a
  cache that suspends would fail half-way.
- **D7: a nested `NotFound`.** *Proposed:* `404` only for the callback's own key, registration or activation failure,
  recorded on the callback's token like the `503` refusal. A `NotFound` that escapes a turn answers `500`.
  *Alternative:* keep `404`, as before 011.
- **D8: logger failures.** *Proposed:* all runtime diagnostics run after the deciding transition, through
  `diagnose()`, and a logger exception never changes an outcome. That includes the success-path warning, which today
  fails the activation. *Alternative:* keep the current split.
- **D9: a key-addressed public deactivation**, for example `ActorRuntime::deactivate(ActorReference)`. *Proposed:*
  defer. It is additive and not needed for the redesign.
- **D10: the deactivate callback on a vacant key.** Pre-existing behavior, noticed while writing this document: the
  callback activates the actor, which runs `onActivation()`, only to deactivate it. *Proposed:* out of scope here.
  Record it as a separate work item if wanted.
- **D11: a failed clearing of a dirty key at activation.** *Proposed:* the activation fails with `404`, and the key
  stays dirty. *Alternative:* `503`, to invite a retry.

## Prototypes

- Two disposable probes, `destroy.php` and `unwind-suspend.php`, ran on PHP 8.5.12 on 2026-11-19.
  They verified the mechanics behind D6: `finally` runs,
  `catch` does not, and suspending during the unwind throws `FiberError`. Disposable, not committed.
