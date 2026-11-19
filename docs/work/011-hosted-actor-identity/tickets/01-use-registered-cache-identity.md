# 011/01 Use the registered identity for deactivation

[Spec](../spec.md). No dependencies.

Keep the incoming actor reference on the activation and use the same identity for cache construction and deactivation. Preserve existing direct deactivation calls where no registered callback identity is available.

Activate the same class under two registered aliases with the same ID and separate file cache entries. Deactivate one via the callback and verify that it clears only its own cache, including after a deactivation hook writes state. Run nested-turn and failed-commit cleanup regressions. Complete when lookup, state ownership, and cleanup agree for both aliases.

## Execution record

Implemented 2026-11-19 on `fix/actor-state-and-hosted-identity`, base `e113fde46b8d16ec31f589c81e2763356797a98a`.

`ActorActivation` keeps the inbound `ActorReference`. A requested deactivation takes that reference as the cache owner,
and `deactivateActor()` uses it outside a turn too. The cache is still cleared only after the final commit or after a
failed turn, as before. Without an activation, a direct call clears the type the actor declares, as before.

Red, observed with `src/` stashed:

- `HostedActorIdentityTest::testTheDeactivateCallbackClearsOnlyTheCacheOfTheAddressedAlias`: the deactivated alias
  kept its cache file.
- `HostedActorIdentityTest::testDeactivationOutsideATurnClearsOnlyTheCacheOfTheNamedAlias`: same failure.

Green: both pass. The callback test registers one class as `AliasA` and `AliasB` with the same ID and the file cache,
and drives `DELETE /actors/AliasA/{id}` through `DaprAppHandler`. `onDeactivation()` writes state. The test asserts
that the commit goes to `/v1.0/actors/AliasA/{id}/state` with the write and that `AliasA` has no cache files. It also
asserts that `AliasB` still holds its cached value. Each test uses its own random actor ID and removes only its own
cache directories.

Regressions: the 13 `ActorLifecycleTest` cases pass unchanged. They cover nested turns, a single outermost commit,
deactivation in a nested turn, rejected commits, a throwing `onDeactivation()` and direct deactivation outside a turn.

Not checked: native integration (`composer integration-tests`). No Docker or Dapr CLI was available. The GitHub
workflow runs only on pull requests to `main`.

## Round 1 repair (011-R1, 011-R4)

Acceptance: a direct `deactivateActor()` on an instance the runtime holds uses that activation's stored inbound
reference, with or without `$actorType`. The deactivate callback routes by the full inbound reference and acts on the
activation only when it holds the resolved actor. An instance the runtime does not hold keeps the declared-reference
fallback but never drops or clears a different live activation. Test cache directories are registered before any turn.

Implemented on top of `49496cb23c55ef63aa3ae9d01de7b1cf496044b9`. `deactivateActor()` finds the activation that holds
the instance and passes its reference to the new `@internal` `deactivateAddressed()`, which the deactivate callback
calls with the inbound reference. Without an owning activation, it falls back to `$actorType` or the declared type.
`deactivateAddressed()` skips `forget()` and logs a warning when a different instance is active under that key.

Red, observed with only the tests applied:

- `testDirectDeactivationOfAnOwnedInstanceUsesTheAliasItWasActivatedUnder` (declared type `HostedDeclared` and
  `AliasA` registered for one class): without a type, and with `HostedDeclared`, the `AliasA` cache stayed and the
  `HostedDeclared` activation was dropped.
- `testTheDeactivateCallbackRoutesByTheInboundIdNotTheIdTheActorNormalizes` (`DELETE /actors/Numbered/00{n}` while
  `{n}` is also active, `getId()` answers the integer): the addressed cache stayed.
- `testAnUnownedInstanceDoesNotDeactivateTheLiveActivationItsIdentityCollidesWith` (`deactivateActor()` variant): the
  live activation lost its cache.

Green: `HostedActorIdentityTest` passes 14 tests. The tests check the cache files of both identities, that the other
activation returns the same instance and that the deactivated one is recreated. `HostedNumericActor::instance()`
identifies instances through the PSR-15 handler. `testAnUnownedInstanceWithoutATypeHasTheCacheOfItsDeclaredTypeCleared`
covers the fallback. Mutation checks, each reverted and confirmed identical: removing the ownership check in
`deactivateAddressed()` failed the `deactivateAddressed()` collision case, and forcing `$collides = false` failed both
collision cases.

011-R4: `setUp()` registers the `AliasA`, `AliasB`, `HostedDeclared` and both `Numbered` directories before any turn.
`cacheFiles()` asserts that a directory is registered. The existing direct test asserts that `AliasA` held
`{"value":"a"}` before deactivation. Teardown removes only `*.actor` files and the registered per-ID directories.

Regressions: the 13 `ActorLifecycleTest` cases and `ActorTest`, `ActorRuntimeWithoutContainerTest` pass unchanged.
Not checked: native integration; no Docker or Dapr CLI was available.

## Round 2 repair (011-R5, 011-R1)

Implemented on top of `321fd2a75ac8b4ee66674b209137701f603a6ec0`. `deactivateAddressed()` is now `final`. It pushes
the inbound reference into a `WeakMap` scope keyed by the actor instance, then calls `$this->deactivateActor($actor,
type)`, so an override is called. Base `deactivateActor()` uses the innermost scoped reference of that instance when
`$actorType` is null or equal to its type. Otherwise it uses the owner lookup as before. The unowned path, now in the
private `deactivateUnder()`, decides in `forgetUnlessAnotherIsActive()` whether to forget the key. That check runs
after `onDeactivation()`, not before.

Red, observed with base `src/Actors/ActorRuntime.php` from `321fd2a` and the new tests:

- `testTheDeactivateCallbackGoesThroughAnOverriddenDeactivateActorAndKeepsTheAddressedId`, both data sets (a
  `DELETE /actors/Numbered/00{n}` of its own and one sent from inside a turn on that actor). The tests use a
  `HostedRecordingRuntime` wired into `DaprAppHandler`. The override recorded `[]`.
- `testAnOverriddenDeactivateActorDeactivatesTheAddressedIdOfAnInstanceTheFactoryReuses`: the override recorded `[]`.
- `testAnActivationThatAnUnownedInstanceStartsWhileDeactivatingIsKept`: `deactivateActor($stranger, 'AliasA')` with
  `AliasA` vacant. The stranger's `onDeactivation()` activates `AliasA` and writes `fresh`. The new activation's cache
  was cleared (0 files).

Green: all pass. Mutation checks, each reverted and confirmed with `cmp` against the fixed copy:

- Ignoring the scoped reference failed the reused-instance test: the owner lookup alone cannot tell `00{n}` from `{n}`.
- Forgetting regardless of the live owner failed the R1 test and both cases of the existing collision test.

Not checked: native integration.

## Round 3 repair (011-R5, 011-R1)

Acceptance: see the spec's round 3 section. Implemented on top of `25c0b29feaeb0adc27f9d46b0517478fd8a16c2b`.

011-R5: `deactivateAddressed()` runs the override through a per-instance `ReferenceScope`, so the base
`deactivateActor()` reads the reference of the callback in its own Fiber. The scope unwinds in `finally`.
011-R1: `deactivateUnder()` passes the activation it found before `onDeactivation()` to
`forgetUnlessAnotherIsActive()`, which forgets the key only when it is vacant or still holds that activation with
this instance.

Red, observed with base `src/` and the new tests:

- `testOverlappingDeactivateCallbacksOnAReusedInstanceEachDeactivateTheIdTheyAddressed`: one reused
  `HostedNumericActor` is active as `00{n}` and `{n}`. `DELETE /actors/Numbered/00{n}` and `DELETE .../{n}` run through
  the normal `DaprAppHandler` in two Fibers, and the `HostedRecordingRuntime` override suspends before calling the base
  implementation. Failed with "the leading-zero id left no cache once its own callback ended": its `FileCache` entry
  stayed. Green: the entry is gone at that point, the override recorded both callbacks, and both ids start afresh
  (their `onActivation()` sees `00{n}` and then `{n}` again).
- `testAnActivationOfTheSameInstanceThatItsOwnDeactivationStartsIsKept`: a reusing factory hands the no-longer-held
  instance to the `AliasA` activation that its `onDeactivation()` starts. Failed with 3 activations instead of 2: the
  fresh activation was forgotten. The different-instance case,
  `testAnActivationThatAnUnownedInstanceStartsWhileDeactivatingIsKept`, still passes.

Mutation checks: a `ReferenceScope` that ignores the Fiber failed the R5 test. Comparing only the instance after the
hook failed the R1 same-instance test. Both reverted and confirmed with `cmp`.

Not checked: native integration and CI.

## Round 4 repair (011-R10, 011-R11, 011-R1 regression)

Acceptance: see the spec's round 4 section. Implemented on top of `bb2e8396b77bac3f7fd59018c5c0641f03bb8c3e`.

011-R10: `resolveActor()` runs each loan inside a per-instance turn `ReferenceScope`. Base `deactivateActor()` uses
the turn's reference, after the addressed reference and before the owner lookup, when `$actorType` is null or names
the turn's type. Red, with base `src/`:
`testDeactivatingAReusedInstanceInATurnDeactivatesTheActivationOfThatTurn` has one reused instance live as `AliasA`
and `HostedDeclared`. It calls `deactivateActor($actor)` in an `AliasA` turn, after a nested `HostedDeclared` turn
returned. With helpers set up, the `onDeactivation()` timer went to `HostedDeclared`. With a four-argument runtime
and no helper setup, the `AliasA` cache stayed. Green: the hook ran once and addressed `AliasA`, the `AliasA` cache is
gone and that alias activates afresh, and `HostedDeclared` keeps its cache and its activation.

011-R11: red, `PUT /actors/AliasA/%FF/method/put` through `DaprAppHandler` answered 500 `ERR_CALLBACK_FAILED`.
Green: 404 `ERR_ACTOR_NOT_FOUND`, no activation and no sidecar request.
`testAJsonExceptionATurnThrowsIsNotMappedToNotFound` checks that the loan does not run for the bad id and that a
turn's own `JsonException` passes through.

011-R1 regression: `testAnActivationOfTheSameInstanceThatItsOwnDeactivationStartsIsKept` now writes the new
activation's cache while the old deactivation runs, and asserts that it survives. The cache is written directly,
because the reused instance writes into its first activation's state. Mutation, reverted with `cmp`: comparing only
the instance after the hook failed on that cache assertion.

Round 5 found 011-R12. `testAWithdrawnAliasCannotInvokeACachedActivation` first warms the activation through the
public callback, then withdraws the alias. The callback returned 200 before the repair. After restoring
registration validation before activation reuse, it returns `404 ERR_ACTOR_NOT_FOUND` without a second sidecar
request. Independent sign-off on this repair is pending.

## Renewed review round 1 repair (011-R13, 011-R14)

Acceptance: see the spec's renewed review round 1 section. Implemented on top of
`f0544e5f1bc54bb3f2a1f2d78fedc08ae66fe8b4`.

011-R13: `deactivateAddressed()` enters the addressed reference in the turn scope, and the separate `addressed`
`WeakMap` is removed. `testADeactivationInATurnThatTheDeactivateCallbackNestsDeactivatesTheActivationOfThatTurn` runs
`DELETE /actors/Numbered/00{n}` through `DaprAppHandler` with a `HostedRecordingRuntime` and a factory that reuses one
instance for `00{n}` and `{n}`. The override's first call resolves a turn on `{n}` and calls `deactivateActor($actor)`
in it. The test records, after that nested turn, which id `onDeactivation()` addressed and the cache files of both
ids. Red, with base `src/`: the nested call deactivated `00{n}`, and the `{n}` cache stayed. Green: the nested call
deactivated `{n}`, whose cache is gone, while `00{n}` keeps its cache until the callback. The callback then
deactivates `00{n}`, both ids activate afresh, and the override saw `[{n}, null]`, then `[{n}, 'Numbered']`.

011-R14: `forgetUnlessAnotherIsActive()` requests the deactivation of the same live activation when a turn runs on it,
and no longer drops it. `testAnActivationThatATurnEntersWhileItsDeactivationWaitsIsDeactivatedAfterThatTurnCommits`
uses `AliasA` with the `FileCache`. A direct `deactivateActor($actor)` finds the activation idle, and its hook
suspends its Fiber. A turn in a second Fiber writes `b` and suspends. Red, with base `src/`: when the hook resumed, the
`AliasA` cache was already gone while the turn had not committed. Green: the cache still holds `a` at that point, and
only one commit was sent. After the turn resumes, its commit sends the write `b`, the cache is gone, the hook ran
once, and `AliasA` activates afresh.

Not checked: native integration and CI.

## Renewed review round 2 repair (011-R15, 011-R16)

The coordinator also verified that direct deactivation during commit raises `ActorBusy` before the hook runs, and a
callback receives `503` while a custom cache is clearing that key. Both regressions failed before the follow-up
and retry successfully after the original work finishes.

Acceptance: see the spec's renewed review round 2 section. Implemented on top of
`7fda976c51aeeb010007057ffe770c1ab197c4f4`.

011-R15: the tests use a sidecar transport that suspends the Fiber of the commit request until the test resumes it.
`testATurnThatArrivesWhileADeactivatedActivationCommitsIsRefusedAndItsRetrySendsItsWrite` follows the reported
sequence. The idle deactivation's hook waits, turn B writes `b` and waits, the hook returns and requests the
deactivation, and B's commit waits on the sidecar. Turn C on `AliasA` starts in its own Fiber, writes `c` and waits.
A turn on `AliasB` meanwhile commits normally. Red, with base `src/`: C reported success, and the sidecar received
only `a`, `other` and `b`. Green: C is refused with `ActorBusy` before its loan runs, and B commits `b`. The `AliasA`
cache is cleared after that commit. The retry of `c` sends `c` on a fresh activation, and the hook ran once.
`testATurnThatArrivesWhileAnOutermostTurnCommitsIsRefusedUntilTheCommitEnded` covers a plain commit that succeeds
(the retry reuses the activation) and one that fails with `500` (B throws `SaveStateFailure`, and the retry activates
afresh). Both were red at the base in the same way. `testTheCallbackOfATurnThatArrivesWhileAnOutermostTurnCommitsAnswers503`
answered `200` at the base. It now answers `503 ERR_ACTOR_BUSY` and sends nothing, and its retry answers `200` and
sends `c`.

011-R16: the misplaced comment was removed.

Not checked: native integration and CI.

## Renewed review round 3 and author audit (011-R17 to 011-R20, 011-R22, 011-R23)

Acceptance, dispositions and the full evidence: see the spec's renewed review round 3 section. Implemented on top of
`2bba195cf7032cb8b7bc77fc2e4ee33ee4a99e66`.

`ActorActivation` replaces its `ending` flag with the phases `Committing`, `Ending` and `Retiring` (011-R20).
`ActorRuntime::retire()` replaces `forget()`. It keeps the activation in the map, refusing turns and deactivations,
until its own cache clearing ended, and only then removes it (011-R17, 011-R18). `succeedTurn()` abandons the
activation only when the commit fails. A failed eviction after the commit propagates without a rollback or a second
retirement (011-R17). The cache of an instance the runtime does not hold is cleared under a held key that only its
holder releases (011-R22). `ActorCallbacks` answers `503` only when its loan never ran (011-R19).

The new tests use `HostedSuspendingFileCache`, which now waits only inside a Fiber, and `HostedFaultyFileCache`, whose
next `clearActor()` fails and whose next `reset()` waits. Red with `2bba195` `src/`: the overlapping-deactivation case
and the unheld-instance case lost the replacement's cache. The eviction case dropped the replacement. The retiring
alias case raised no `ActorBusy`, and the hook ran again. The nested-busy callback answered `503`. Green: all pass,
and `testADeactivationThatEndsWhileTheOutermostTurnCommitsHappensAfterTheCommit` covers the `Committing` to `Ending`
transition (011-R23).

Not checked: native integration and CI.

## Fresh review round 1 repair (011-R17 to 011-R22, 011-R24, 011-R25)

Acceptance, dispositions and the full evidence: see the spec's fresh review round 1 section. Implemented on top of
`2e78910e4376d12a3030250ee10e14bb3a243baa`.

`ActorRuntime` splits the former `heldKeys` into an activation reservation per key, which holds the instance once
built, and an eviction claim per vacant key. A deactivation that runs its hook outside a turn registers a
`PendingDeactivation` before the hook can wait. Every cache clearing of the key marks those records, so a finalizer
that resumes after a sibling cleared the key leaves it alone (011-R17, 011-R22). One that resumes while the key is
being activated defers its clearing to the reservation, which clears once if the activation fails (011-R24). The owner
lookup includes reservations, and `onActivation()` runs in the instance's turn scope (011-R21). Several owners that
the type does not narrow to one are refused with `IllegalStateTransition` instead of falling back to the declared type
(011-R18). `ActorCallbacks` passes a `CallbackLoan` and answers `503` only for the base admission's own refusal of it
(011-R19). `ActorActivation::leaveTurn()` checks before it decrements (011-R20). A failing configuration lookup is
`NotFound` again (011-R25).

Red with `2e78910` `src/`: 11 new `HostedActorIdentityTest` cases failed, one raised an error, and both
`ActorActivationTest` cases failed. Green: all pass, and full PHPUnit passed 1,275 tests. Pinned lint, analyze and
format are clean.

Not checked: native integration and CI.

## Fresh review round 2 repair (011-R18, 011-R19, 011-R24, 011-R26 to 011-R28)

Acceptance, dispositions and the full evidence: see the spec's fresh review round 2 section. Implemented on top of
`1f95af30d7b6bfb37363471ed0565e9e8cc57b5e`.

`ActorRuntime::ownerOf()` replaces `ownersOf()`. It returns the single holder of an instance, or the one holder that
`$actorType` picks among several, and refuses a pick of none or several (011-R18). `deactivateActor()` calls it again
after the actor's own `getId()` and `getType()` returned, right before the declared-type fallback (011-R26).
`assertAvailable()` records the refusal on the callback's loan where it throws it, and `resolveActor()` no longer
catches `ActorBusy` (011-R19). A failed activation clears the deferred cache while still reserved, releases the key,
and only then logs through `diagnose()`, which drops logger failures, so `NotFound` with its root error always reaches
the caller (011-R24). The reservation, the pending-deactivation record and the callback loan hold enums or the exact
refusal instead of nullable fields and booleans (011-R27). A failed clearing during an overlapping deactivation reports
each error to its own caller and is not repeated (011-R28).

Red with `1f95af3` `src/`: 7 of the 10 new `HostedActorIdentityTest` cases failed for the reported reasons. Green: all
pass, `ActorRuntimeRecordsTest` passes, and full PHPUnit passed 1,288 tests. Pinned lint, analyze and format are clean.

Not checked: native integration and CI.

## Fresh review round 3 coverage

The R19 test checks the exact refusal from a distinct reference object. The R28 test resumes the waiting hook
both before and after replacement activation, for an idle activation and a vacant key. The pre-replacement cases
catch a second cache clear when the first attempt throws and loses its claim. See the spec for the mutation results
and native verification.

Sol approved the final test changes and closed R19 and R28 at `df8f03c91f5170331673f10f4097211ad2be31ed`.
