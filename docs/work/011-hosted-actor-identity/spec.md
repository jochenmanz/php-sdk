# Carry the registered actor identity through activation

Audit follow-up on 2026-11-19 at `cb4e017c82fa809428027185bbac8976149e16dd`. No work-item dependencies. [Original actor callback agreement](https://github.com/jochenmanz/dapr-php-sdk/blob/5f60224/docs/work/001-app-callback-handler/spec.md)

The hosted runtime constructs an actor and calls `onActivation()` before binding the handler and reference used by the SDK's timer and reminder helpers. Proxy creation initializes those fields. Deactivation also looks up the active instance by the callback alias but can clear the cache under the actor's declared type. [ActorRuntime](../../../src/Actors/ActorRuntime.php) · [ActorTrait](../../../src/Actors/ActorTrait.php) · [ActorProxy](../../../src/Actors/ActorProxy.php)

Carry the incoming actor reference through state, helper calls, and cache cleanup. Initialize the SDK-provided helpers before the activation hook. Keep external `Actor` implementations and custom object factories compatible. Preserve proxy setup, nested-turn behavior, atomic state commit, and cache cleanup after the final commit.

Verify callback activation for an aliased actor with a timer or reminder call and deactivation that clears only the intended cache namespace.

- [011/01 Use the registered identity for deactivation](tickets/01-use-registered-cache-identity.md)
- [011/02 Initialize hosted timer and reminder helpers](tickets/02-initialize-hosted-actor-helpers.md)

Status: both tickets implemented in `65a9f7f1bda5cd699a979444231f6897cc7ff11c` against base
`e113fde46b8d16ec31f589c81e2763356797a98a`. Whole-spec review round 1 accepted four findings (011-R1 to 011-R4). All
four are repaired in `321fd2a75ac8b4ee66674b209137701f603a6ec0`. Whole-spec review round 2 accepted 011-R5 to
011-R7 and the CI-only pinned analyzer findings. They are repaired on top of `321fd2a` (committed after the CI-only
`51e2251`, which changes no PHP). Whole-spec review round 3 accepted R2 to R4 and R7, and found that the round 2
repairs of R1, R5 and R6 do not hold under Fiber-interleaved turns or a reused instance. It also added 011-R8. Those
four are repaired in `bb2e8396b77bac3f7fd59018c5c0641f03bb8c3e`. Review round 4 accepted 011-R9 to 011-R11 and a
stronger R1 regression. They are repaired on top of `bb2e839` (see the round 4 section). Round 5 found 011-R12,
repaired in `f4390e9`. Renewed review round 1 resolved R12 and found 011-R13 and 011-R14, repaired on top of `f0544e5`
(see the renewed review round 1 section). Renewed review round 2 resolved R1 to R14 and found 011-R15 and the
optional 011-R16, repaired on top of `7fda976` (see the renewed review round 2 section). Renewed review round 3 on
`2bba195` found 011-R17 to 011-R20. An author audit of the whole spec added 011-R21 to 011-R23. All are repaired on
top of `2bba195` in `2e78910` (see the renewed review round 3 section). Fresh review round 1 on `2e78910` found that
the repairs of 011-R17 to 011-R22 do not hold on every schedule, accepted 011-R23, and added 011-R24 and 011-R25. They
are repaired in `1f95af3` (see the fresh review round 1 section). Fresh review round 2 on `1f95af3` found that the
repairs of 011-R18, 011-R19 and 011-R24 do not hold on every path, and added 011-R26 to 011-R28. They are repaired on
top of `1f95af3` (see the fresh review round 2 section). Both tickets are approved at
`df8f03c91f5170331673f10f4097211ad2be31ed` after Sol's whole-spec review and its follow-up on the three regression
tests. Each ticket's execution record holds its evidence.

Verification of the first implementation: focused actor, cache, lifecycle, callback and bridge tests passed 247 tests
with 742 assertions. Full PHPUnit passed 1,208 tests with 4,680 assertions; its 27 notices are the same as at the base.

Verification of the round 1 repair, observed on 2026-11-19 on `49496cb23c55ef63aa3ae9d01de7b1cf496044b9` with the
repair applied: `HostedActorIdentityTest` passed 14 tests with 107 assertions. The focused actor, callback, cache and
framework bridge tests (the 33 files under `tests/` named for actors, callbacks, caches, Laravel, Symfony, the app
handler or object factories) passed 498 tests with 1,646 assertions, against 489 tests at `49496cb`. Full PHPUnit
passed 1,217 tests with 4,767 assertions, against 1,208 tests at `49496cb`; both report 27 PHPUnit notices. Mago lint
found no issues. Mago format reports the same 7 files as at `49496cb`, none of them changed here. Mago analyze reports
the same 18 findings as at `49496cb`, none in changed files. Live sidecar integration is unverified: no Docker or Dapr
CLI was available, and the branch was not pushed to run CI.

## Round 1 repair acceptance

Behavior:

- 011-R1: `deactivateActor($actor)` on an instance the runtime holds deactivates the activation that holds that very
  instance, under its stored inbound reference, with or without `$actorType`. Another live activation with the same ID,
  including one under the type the class declares, keeps its instance and its cache.
- 011-R1: the deactivate callback routes by the full inbound reference (`actorType` and the raw `actorId`, such as
  `007`), not by `getId()`. It acts on that activation only when the activation holds the actor the turn resolved.
- 011-R1: an instance the runtime does not hold still runs `onDeactivation()` and has the cache of `$actorType`, or
  else its declared type, cleared under its reported ID, unless a different instance is active there. That activation
  stays active and keeps its cache, and the runtime logs a warning.
- 011-R2: when the object factory already bound an `ActorHandler` through the trait's `init()`, the runtime keeps that
  handler and sets only the inbound reference. Unbound trait helpers get the host handler and the inbound reference
  before `onActivation()`.
- 011-R3: an actor that uses `ActorTrait` but declares its own `init()`, also when it keeps the trait method under an
  alias, has neither method called by the hosted runtime, and its helpers stay unbound.

Constraints:

- Outermost-turn ordering, cache clearing after the final commit, failed-commit cleanup and reentrant nested turns do
  not change. The existing lifecycle tests pass unchanged.
- The public `deactivateActor(Actor $actor, ?string $actorType = null)` signature and its declared-type fallback stay.
- Four-argument `ActorRuntime` construction, the proxy contract, class and method routing and the framework token
  wiring do not change.
- 011-R4: the test registers every file cache directory it can create in `setUp()`, before any turn runs. The direct
  test asserts that it persisted the alias cache it then expects cleared. Teardown removes only `*.actor` files and the
  per-ID directories the test registered.

## Compatibility decisions

Recorded 2026-11-19 for the 011 commit on `fix/actor-state-and-hosted-identity`.

- `ActorRuntime::__construct()` takes an optional fifth parameter, `?ActorHandler $actorHandler = null`. Existing
  four-argument calls still work: helpers the factory left unbound stay uninitialized. `DaprAppBuilder` passes its
  actor handler. The Laravel and Symfony containers autowire their `ActorHandler` service, which carries the shared
  `ReentrancyTokenContext`.
- The runtime calls `init()` only when the actor's `init` method is the `ActorTrait` method itself, checked by its
  file and start line. A custom `Actor` without the trait, or an actor that overrides `init()` (also while keeping the
  trait method under an alias), is not called and sets up its helpers itself or through its factory. A method-name
  check alone could call an unrelated `init()`.
- When the trait's handler is already bound, typically because a custom `ObjectFactory` called `init()`, the runtime
  keeps that handler and writes only the trait's `reference` property with the inbound reference. This also applies
  to a four-argument `ActorRuntime`. There, unbound helpers stay uninitialized as before.
- The public `Actor` interface, `ObjectFactory`, `CacheInterface`, `ActorProxy` and the reentrancy wiring are
  unchanged. `ActorActivation` is internal; its constructor now takes the inbound reference, and
  `requestDeactivation()` no longer takes one.
- `deactivateActor()` keeps its signature. An instance the runtime holds is deactivated under the reference it was
  activated with. `$actorType` only chooses between activations if a factory handed one instance to several. Without
  an owning activation, the cache is cleared under `$actorType`, or else the declared type, and the reported ID, as
  before. A different live instance under that key is neither dropped nor cleared.
- `ActorRuntime::deactivateAddressed(ActorReference $reference, Actor $actor)` is new, public, `final` and marked
  `@internal`. The deactivate callback calls it with the inbound reference. It calls `deactivateActor($actor, type)`,
  so a subclass override is still called (round 2, 011-R5), while the base implementation reads the addressed
  reference from a scope keyed by the actor instance and, since round 3, by the current Fiber. The scope ends when
  the call returns or throws, applies to no other instance or Fiber, and is ignored when the override passes another
  type.
- Superseded in round 4 (011-R9): ~~Round 3: `ActorTrait` has a third private property, `?ReferenceScope
  $helperReferenceScope = null`~~. `ActorTrait` keeps its two properties of the base. `getActorReference()` asks the
  internal `Dapr\Actors\Internal\HelperReferences` registry for the reference of the current Fiber, or else answers
  the `reference` property. The registry is a static `WeakMap` keyed by the actor instance itself, so a clone gets no
  scope from the instance it was cloned from, and a class that uses the trait may declare a property of any name. The
  hosted runtime registers a scope for the actors whose helpers it sets up. `ReferenceScope` and `HelperReferences`
  are internal. Proxies, custom `init()` actors and actors the runtime does not set up never get a scope, so they
  behave as before.
- Round 3: the trait's `reference` property is written once per activation and no longer per turn. Helper calls and
  `getActorReference()` address the turn running in the current Fiber. Code that reads `$this->reference` directly,
  in a class that uses the trait itself, sees the latest activation's reference. For an instance that serves one
  activation, as with the default factories, nothing changes.
- `ActorRuntime` carries a `@mago-expect lint:too-many-methods` for the added entry point.
- An `onActivation()` failure still answers the callback with `404 ERR_ACTOR_NOT_FOUND`, and nothing is activated.

## Round 2 repair acceptance

Recorded 2026-11-19. Base `321fd2a75ac8b4ee66674b209137701f603a6ec0`.

- 011-R5: the deactivate callback calls a subclass's `deactivateActor()` override with the actor and the addressed
  type. The base implementation then acts on the exact addressed reference, such as `Numbered/007`, also inside a
  nested turn and when the factory hands one instance to `007` and `7`. The scope does not reach other instances or
  outlive the callback.
- 011-R1: for an instance the runtime does not hold, the live owner of the key is checked when `onDeactivation()` has
  returned. An activation that the hook started under the key, which was vacant at the start, keeps its instance and
  its cache. The warning is logged at that point.
- 011-R6: the helper reference of `ActorTrait` is scoped to each activation and turn on an instance. When a factory
  reuses one instance for `AliasA` and `AliasB`, a turn on `AliasA` addresses `AliasA` again after a nested `AliasB`
  turn. The helper reference is restored for the enclosing scope only. After the outermost scope it keeps its value,
  so the behavior of an instance that is not reused does not change. Scopes are removed by key, not by position,
  because Fiber-interleaved turns need not end in order. We chose a per-instance `WeakMap` over replacing the
  factory's behavior because it is small and needs no coordinator decision.
- 011-R7: the constructor docblock and `docs/actors.md` state that a handler the factory bound addresses the inbound
  reference even with four arguments. A test covers that path.
- CI analyzer (`composer analyze`, mago 1.44.0): the two `ReflectionProperty` class-string errors are removed. The
  trait's properties are now read through `ReflectionMethod::getDeclaringClass()->getProperty()`. The two nullable
  access errors are removed with an explicit `$activation !== null` check. Turn completion moved into `succeedTurn()`,
  and activation into `activate()`, so that `resolveActor()` stays within the pinned Halstead lint threshold.


Verification of the round 2 repair, observed on 2026-11-19 with the repair applied on top of `321fd2a`:

- Red before the repair: pinned `composer analyze` (mago 1.44.0) reported 4 errors in `src/Actors/ActorRuntime.php`.
  They were two `possibly-invalid-argument` at lines 176 and 177, then `possibly-null-property-access` at line 267 and
  `possible-method-access-on-null` at line 268. Pinned `mago lint` and `mago fmt --check` reported no issues.
- Green after the repair: pinned `composer analyze`, `composer lint` and `vendor/bin/mago fmt --check` report no
  issues. Global mago 1.60.2 still reports the same 18 findings as at `49496cb`, none in `ActorRuntime.php`.
- `HostedActorIdentityTest` passed 20 tests with 148 assertions. With only the test file applied on top of `321fd2a`,
  the four new regressions for R5, R1 and R6 failed (see the tickets). The focused actor, callback, cache and bridge
  filter passed 516 tests with 1,714 assertions. Full PHPUnit passed 1,223 tests with 4,808 assertions and 27 PHPUnit
  notices, against 1,217 tests at `321fd2a` with the same notices.
- Not checked: native integration. The PHP process segfault after all 38 assertions pass is investigated separately
  by the coordinator.

## Round 3 repair acceptance

Recorded 2026-11-19. Base `25c0b29feaeb0adc27f9d46b0517478fd8a16c2b`.

- 011-R5: deactivate callbacks that overlap on one instance in separate Fibers, for example `DELETE Numbered/007` and
  `DELETE Numbered/7` with a factory that reuses the instance and a `deactivateActor()` override that waits on a Fiber
  before it calls the base implementation, each deactivate the activation they addressed. The leading-zero
  activation and its cache are gone when its own callback ends. The override is still called, and the scope unwinds
  when the call returns or throws.
- 011-R6: helper calls resolve the reference at call time, for the current Fiber. A turn on `AliasA` that resumes
  while a turn on `AliasB` of the same instance waits addresses `AliasA`. A nested turn that returns or throws leaves
  the enclosing turn's reference in place. A handler the factory bound, proxies and actors with their own `init()`
  behave as before. Per turn, the runtime does no reflection: it looks the scope up in a per-instance `WeakMap`.
  Scopes are per instance and per Fiber and are emptied when their call ends, so no global scope accumulates.
- 011-R8: `onDeactivation()` runs with helpers that address the activation that is deactivated, also for an idle
  `AliasA` on an instance that served an `AliasB` turn since. When that deactivation runs inside an `AliasB` turn, the
  turn addresses `AliasB` again afterwards.
- 011-R1: for an instance the runtime does not hold, the key is forgotten after `onDeactivation()` only when it is
  vacant or still holds the activation found before the hook, holding this instance. An activation that the hook
  started is kept with its cache, also when the factory handed it the same instance.

Both scopes use one internal type, `Dapr\Actors\Internal\ReferenceScope`. It follows the Fiber-local pattern of
`Client\ReentrancyTokenContext`: a `WeakMap` of stacks keyed by Fiber, plus a stack for code outside any Fiber. Calls
on one Fiber nest strictly, so it pops by position. The round 2 key counter and `enterScope()`/`leaveScope()` are
removed.

Verification of the round 3 repair, observed on 2026-11-19 with the repair applied on top of `25c0b29`:

- Red, with base `src/` and the new tests: five `HostedActorIdentityTest` cases failed for the expected reasons (see
  the tickets). `testHelpersAddressTheEnclosingTurnAgainAfterANestedTurnOnTheInstanceThrows` passed at the base as
  well; it guards the nested-throw path.
- Green: `HostedActorIdentityTest` passed 26 tests with 170 assertions, and `ReferenceScopeTest` 3 tests with 8
  assertions. Full PHPUnit (`composer test`) passed 1,232 tests with 4,838 assertions and 27 PHPUnit notices, against
  1,223 tests and the same notices at round 2.
- Pinned `composer lint` and `composer analyze` (mago 1.44.0) report no issues, and `vendor/bin/mago fmt --check`
  reports all files formatted. `git diff --check` is clean.
- Mutation checks, each reverted and confirmed with `cmp`: a `ReferenceScope` that ignores the Fiber failed the R5,
  R6 and Fiber `ReferenceScopeTest` cases. Comparing only the instance after the hook failed the R1 same-instance
  case. Running `onDeactivation()` outside the helper scope failed both R8 cases.
- Not checked: native integration (`composer integration-tests`) and CI. The branch was not pushed. The Fiber cases
  are covered only by these unit tests; the integration suite does not interleave turns.

## Round 4 repair acceptance

Recorded 2026-11-19. Base `bb2e8396b77bac3f7fd59018c5c0641f03bb8c3e`, which passed both GitHub workflows.

- 011-R9: helper scopes live in `HelperReferences`, a weak registry keyed by the actor object, and no longer in a
  trait property. Round 3 stored the scope in `ActorTrait::$helperReferenceScope`. A factory that clones a set-up
  instance copied that property shallowly, so the clone shared the original's scope, and a nested turn on the clone
  redirected the helpers of the original to the clone's alias. The property also made a class that declares one of
  that name fail to compose. `initHelpers()` still runs only for the trait's own `init()`, binds the host handler only
  when the helpers are unbound, and writes `reference`. `getActorReference()` falls back to `reference` outside any
  scope.
- 011-R10: `deactivateActor($actor)` called from a turn on `$actor` deactivates the activation of the innermost turn
  on that instance in the current Fiber. This holds when a factory hands the instance to that alias and to the
  declared type, both live. The runtime keeps a per-instance, per-Fiber turn scope (a `WeakMap` of `ReferenceScope`)
  that each turn enters around its loan, for every actor, with or without helper setup. It is separate from the
  helper scope, which `onDeactivation()` points at the reference it deactivates. Precedence: the reference a deactivate
  callback addressed, then the turn, then the owner lookup and the declared-type fallback. `$actorType` naming a type
  other than the turn's still selects among the owners. A nested turn on the instance unwinds, so the enclosing turn
  applies again.
- 011-R11: `resolveActor()` maps only a `JsonException` from the activation key, as for an id that is not valid
  UTF-8 such as a decoded `%FF`, to `NotFound`, logged as before. The callback answers `404 ERR_ACTOR_NOT_FOUND`
  again, as before 011, before any activation, sidecar request or user callback. Exceptions from activation, from
  lifecycle hooks and from turns behave as before. A `JsonException` that a turn throws passes through unchanged.
- 011-R1 regression: the same-instance case now also asserts that the cache which the new activation wrote while the
  old deactivation ran survives that deactivation, not only the activation.

Verification of the round 4 repair, observed on 2026-11-19 with the repair applied on top of `bb2e839`:

- Red, with base `src/` and the new tests: `testTheHelpersOfAnInstanceAndOfItsCloneEachAddressTheirOwnTurn` sent the
  original's timer to `AliasB`. `testDeactivatingAReusedInstanceInATurnDeactivatesTheActivationOfThatTurn` failed in
  both data sets. With helpers set up, the hook's timer went to `HostedDeclared`. Without helper setup, the `AliasA`
  cache stayed. `testAnIdThatIsNotValidUtf8IsNotFoundBeforeAnythingRuns` answered 500 `ERR_CALLBACK_FAILED`.
  `testAJsonExceptionATurnThrowsIsNotMappedToNotFound` failed with an uncaught `JsonException`. Loading
  `HostedPropertyNameActor` was a fatal composition error ("define the same property ($helperReferenceScope) ...
  incompatible"), so `testAnActorThatUsesActorTraitMayDeclareAPropertyNamedLikeTheRuntimeScope` ended the PHPUnit
  process.
- Mutation: comparing only the instance after the hook in `forgetUnlessAnotherIsActive()` failed the strengthened
  R1 case on its new cache assertion. Reverted and confirmed with `cmp`.
- Green: `HostedActorIdentityTest` and `ReferenceScopeTest` passed 35 tests with 242 assertions. The filter
  `/Actor|Callback|Cache|Laravel|Symfony|AppHandler|ObjectFactory|ReferenceScope/` passed 518 tests with 1,784
  assertions. Full PHPUnit (`composer test`) passed 1,238 tests with 4,902 assertions and 27 PHPUnit notices,
  against 1,232 tests and the same notices at round 3.
- Pinned `composer lint` and `composer analyze` (mago 1.44.0) report no issues, `vendor/bin/mago fmt --check`
  reports all files formatted, and `git diff --check` is clean.
- Not checked: native integration and CI on this commit. The branch was not pushed.

## Round 5 review and repair

The independent review of `af7de16` verified 011-R1 through 011-R11 and found 011-R12. Reusing an activation
bypassed registration validation. A host whose `ActorConfig` withdrew a registered alias could still invoke that
actor and commit its writes. The runtime now validates the registration before reusing or creating the activation.
The public callback regression returned 200 before the repair. It now returns `404 ERR_ACTOR_NOT_FOUND` and sends
no further state request. The behavioral repair is pending independent sign-off after round 5.

On `795153a`, the workflows passed after the PHP jobs were updated to regenerate the Composer classmap on cache
hits. A disposable Dapr 1.19.0 fixture also verified timer delivery through both aliases, targeted cache eviction,
and the malformed-ID 404. [All Tests](https://github.com/jochenmanz/dapr-php-sdk/actions/runs/44550862971) ·
[Integration Tests](https://github.com/jochenmanz/dapr-php-sdk/actions/runs/44550862778)

## Renewed review round 1 repair

Recorded 2026-11-19. Base `f0544e5f1bc54bb3f2a1f2d78fedc08ae66fe8b4`. Renewed review round 1 resolved 011-R12 and
found 011-R13 and 011-R14, both must fix and both confirmed by the coordinator's source inspection.

- 011-R13: `deactivateAddressed()` no longer keeps its own `addressed` scope. It enters the addressed reference as the
  innermost entry of the per-instance, per-Fiber turn scope that 011-R10 added. The addressed reference therefore
  belongs to the callback turn that invoked it. When a `deactivateActor()` override nests a turn on the same instance
  under another id, such as `Numbered/7` inside `DELETE Numbered/007`, a direct `deactivateActor($actor)` in that turn
  deactivates `7`. Once the nested turn ended, the override's call to the base implementation deactivates `007`
  again. The rest is unchanged: the exact inbound id on a plain `DELETE`, the override contract, `$actorType` naming
  another type (owner lookup), overlapping Fibers (the scope is per Fiber), and the unwind on return or throw.
- 011-R14: when `deactivateActor()` found the activation idle, `onDeactivation()` can wait on a Fiber while another
  Fiber begins a turn on that same activation. The cleanup after the hook rechecks the live activation. When it is
  still the activation found before the hook, on this instance, and no longer idle, the cleanup calls
  `requestDeactivation()` on it instead of dropping it. The activation is then dropped and its cache cleared after the
  outermost commit of that turn, through the existing turn path. The hook does not run again. A fresh activation that
  the hook started (011-R1) is still kept, and a vacant or still-idle key is still forgotten at once.

Verification, observed on 2026-11-19 with the repair applied on top of `f0544e5`:

- Red, with base `src/` and the new tests:
  `testADeactivationInATurnThatTheDeactivateCallbackNestsDeactivatesTheActivationOfThatTurn` recorded, after the
  nested turn, a deactivation of `00{n}` instead of `{n}`, and the `{n}` cache file stayed.
  `testAnActivationThatATurnEntersWhileItsDeactivationWaitsIsDeactivatedAfterThatTurnCommits` found no `AliasA` cache
  file while the turn was still running: the cleanup had cleared it before the commit.
- Green: `HostedActorIdentityTest` passed 35 tests with 272 assertions. `ReferenceScopeTest` and `ActorLifecycleTest`
  passed 16 tests with 37 assertions. Full PHPUnit (`composer test`) passed 1,241 tests with 4,940 assertions and 27
  PHPUnit notices.
- Pinned `composer lint` and `composer analyze` (mago 1.44.0) report no issues, `vendor/bin/mago fmt --check` reports
  all files formatted, and `git diff --check` is clean.
- Not checked: native integration and CI on this commit. The branch was not pushed. The Fiber cases are covered only
  by unit tests.

## Renewed review round 2 repair

Recorded 2026-11-19. Base `7fda976c51aeeb010007057ffe770c1ab197c4f4`, which passed both GitHub workflows (All Tests
44576406589, Integration Tests 44576406815). Renewed review round 2 resolved 011-R1 to 011-R14 and found 011-R15
(must fix) and 011-R16 (optional).

- 011-R15: once the outermost turn on an activation returned or threw, no turn may begin on that activation until the
  turn committed or rolled back and the activation was kept or dropped. Before the repair, turn C could begin while
  turn B's outermost commit waited on the sidecar in another Fiber. B's commit then reset the shared states and, with
  a deactivation requested, dropped the activation. C reported success, but its write was never sent. The same loss
  happened without a deactivation, because the reset also discards what C wrote.
- Admission decision: the conflicting turn is refused, not queued. A synchronous PHP call cannot wait for a Fiber that
  its host runs. `resolveActor()` throws the new `Dapr\Exceptions\Http\ActorBusy` before the activation's turn count
  changes and before the loan runs. The exception carries the `reference` that was called. The actor callback answers
  `503 ERR_ACTOR_BUSY`. The SDK's `IdempotentRetry` already treats `503` as retryable, but never retries actor calls
  itself, so the caller decides to retry. The refused call changed nothing. Its retry, after the turn ended, runs on the same activation after a successful commit. It runs on a fresh
  activation after a requested deactivation or a failure, and the dropped activation is never reused.
- Constraints: nested and reentrant turns during the loan are unchanged, because the guard applies only while the turn
  count is zero after the outermost turn. A deactivation that ends during the commit still requests deactivation
  (011-R14). Other actor types and ids are not affected. The guard is the `ending` flag of the internal
  `ActorActivation`. `leaveTurn()` sets it for the outermost turn, and `settle()` clears it. A dropped activation
  leaves the runtime's map, so no flag outlives the activation. No scheduler or queue was added.
- 011-R16: the misplaced comment about ids that are not valid UTF-8 above
  `testAWithdrawnAliasCannotInvokeACachedActivation` is removed.

Verification, observed on 2026-11-19 with the repair applied on top of `7fda976`:

- Red, with base `src/` plus only the new `ActorBusy` class, so that the tests could name it: all four new cases
  failed. A turn C that writes `c` and waits in its own Fiber reported success, and the sidecar received only `a`,
  `other` and `b`, or `a` and `b`, never `c`. The callback answered `200` instead of `503`.
- Mutation, reverted and confirmed with `cmp`: removing the reset of `ending` in `settle()` failed all four cases.
- Green: `HostedActorIdentityTest`, `ReferenceScopeTest` and `ActorLifecycleTest` passed 55 tests with 355
  assertions. Full PHPUnit (`composer test`) passed 1,245 tests with 4,986 assertions and 27 PHPUnit notices.
- Pinned `composer lint` and `composer analyze` (mago 1.44.0) report no issues, `vendor/bin/mago fmt --check` reports
  all files formatted, and `git diff --check` is clean.
- The coordinator extended the same admission check to direct deactivation before `onDeactivation()` runs and held
  it through same-key cache eviction, including when a custom cache suspends after the activation was dropped.
  Before this follow-up, a direct deactivation ran during commit and the callback admitted a new turn during eviction.
  Both now report `ActorBusy` before user code runs, and the tests retry successfully after the original work ends.

## Renewed review round 3 and author audit

Recorded 2026-11-19. Base `2bba195cf7032cb8b7bc77fc2e4ee33ee4a99e66`, which passed both GitHub workflows (1,247 unit
tests with 5,005 assertions and 27 notices; 38 integration tests with 178 assertions). Renewed review round 3 found
011-R17 to 011-R20. At the user's request, the author then audited the whole spec and both tickets: activation
admission; the idle, in-turn, ending and retiring states; error paths; cache and registration identity; hooks across
Fibers and nested turns; disposal and fresh replacement; both entry points; and proxy and bridge compatibility. For
each user-defined factory, cache, hook, transport and logger, the audit asked whether it can suspend between a check
and the change that depends on it. Representative schedules were reproduced as failing tests first.

### Lifecycle

`ActorActivation` holds one `ActivationPhase` and no boolean (011-R20). While turns run, the phase says what happens
when the outermost turn ends: `InTurn` (kept), `DeactivationRequested` (dropped, cache cleared) or `Failed` (dropped).
When the outermost turn leaves, `InTurn` becomes `Committing` and the other two become `Ending`. A deactivation that
is requested during the commit moves `Committing` to `Ending`. A failed commit also moves it to `Ending`. After the
commit, `Committing` settles to `Idle`, and `Ending` retires. An idle activation that a direct deactivation drops
retires at once. `Retiring` keeps the activation, and the reference whose cache it clears, in the runtime's map until
the clearing ended. `Committing`, `Ending` and `Retiring` refuse turns and deactivations with `ActorBusy`. The
activation guards each transition and throws `IllegalStateTransition` for any other one, such as a turn entering or a
second retirement.

### Findings and dispositions

- 011-R17 (must fix, Sol). Two operations could both clear one activation's cache, and either one released the
  boolean marker while the other was still clearing. A replacement admitted then lost its cache. Repaired: a retiring
  activation stays in the map until its own retirement removed it, and only that retirement clears the cache. A
  direct deactivation whose hook returns while the activation retires leaves the cleanup to that retirement. The
  commit and the eviction after it are now separate. A failed commit abandons the activation (rollback, then
  retirement). A failed eviction after a successful commit fails the call, but nothing is rolled back and the
  activation is not retired a second time. Tests: `testOnlyOneOfTwoOverlappingDeactivationsClearsTheCacheOfTheActivation`
  and `testAnEvictionThatFailsAfterTheCommitLeavesTheReplacementAlone`.
- 011-R18 (must fix, Sol). While an alias activation's cache was cleared, a direct `deactivateActor($instance)` no
  longer found its owner. It fell back to the declared type, ran `onDeactivation()` again, and could clear that type's
  cache. Repaired by the same rule: the retiring activation is still the owner and refuses the call with `ActorBusy`
  under the alias. After the clearing ended, the runtime no longer holds the instance, and the documented fallback for
  such an instance applies. Test: `testADirectDeactivationOfAnInstanceWhoseCacheIsBeingClearedIsRefused`.
- 011-R19 (must fix, Sol). The callback answered `503 ERR_ACTOR_BUSY` for any `ActorBusy`, including one that a nested
  call raised after the turn had already acted, and one from `onActivation()`. Repaired: `ActorCallbacks` answers
  `503` only when its own loan never ran. An `ActorBusy` from the loan or after it is rethrown, and the app handler
  answers `500 ERR_CALLBACK_FAILED`. `resolveActivation()` no longer passes an `ActorBusy` from the factory, the cache
  or `onActivation()` through: it becomes `NotFound` (`404 ERR_ACTOR_NOT_FOUND`), as for any failed activation.
  Direct `ActorBusy` from `resolveActor()` and `deactivateActor()`, both public signatures, subclass dispatch and the
  `NotFound` mapping of registration errors are unchanged. Tests:
  `testABusyCallThatAnActorMakesAndDoesNotHandleFailsItsCallback`, `testABusyCallThatOnActivationMakesFailsTheActivation`
  and `testAnEvictionThatFailsAfterTheDeactivateCallbackCommittedAnswers500`. The last one passed at `2bba195` as well
  and guards against a cleanup failure being reported as busy.
- 011-R20 (should fix, Sol). `ActorActivation::$ending` is replaced by the phases above. Requested deactivation and
  failure survive every transition: `cacheOwner` is set by `requestDeactivation()` and by the idle retirement, and it
  is read only when the activation retires.
- 011-R21 (must fix, author audit). While a new actor was built and `onActivation()` ran, the key had no entry in the
  map. A turn that arrived meanwhile, for example while a timer that `onActivation()` creates through the helpers
  waited on the sidecar, activated a second instance with the same cache files. The later activation then replaced the
  earlier one in the map. This is present at the base, but 011 makes it reachable through the documented helper path.
  Repaired: the runtime holds the key while it builds and activates the actor, and refuses turns and deactivations
  for it with `ActorBusy`. The key is released in `finally`. Consequence: a call that `onActivation()` makes to its own
  key, or a deactivation of itself, now fails the activation with `404`. Before, a call to its own key recursed without
  end. Test: `testATurnThatArrivesWhileItsActorActivatesIsRefused`.
- 011-R22 (should fix, author audit). 011-R17 on the path for an instance the runtime does not hold: two such
  deactivations of a vacant key could both clear it, and the first released the marker while the second was still
  clearing. Repaired: the key is held for the clearing, only the operation that took it releases it, and a
  deactivation that finds it held leaves the clearing to its holder. Test:
  `testOnlyOneOfTwoDeactivationsOfAnUnheldInstanceClearsTheCache`.
- 011-R23 (should fix, test gap, author audit). No test covered a deactivation requested while the outermost turn
  commits (`Committing` to `Ending`). A mutation that ignored the request kept every test green. Added
  `testADeactivationThatEndsWhileTheOutermostTurnCommitsHappensAfterTheCommit`. It passes at `2bba195` too.

### Pre-existing follow-ups, not fixed here

Each of these is present at `e113fde` and is outside this spec's scope. They are recorded for a later work item.

- A `NotFound` that escapes a turn, such as a nested call to an unregistered type, still answers
  `404 ERR_ACTOR_NOT_FOUND`, as at the base. It is the `NotFound` counterpart of 011-R19.
- Overlapping deactivations of one activation each run `onDeactivation()`. Examples are a direct call whose hook waits
  while the deactivate callback runs, or two direct calls from separate Fibers. The base runs the hook on every call.
- When the cache cannot be cleared after a deactivating commit, the call fails although the commit stands. The sidecar
  may then retry a call that already committed, and the cache files stay for the next activation. The base behaves the
  same, and it also rolled the states back.
- By inspection only, not reproduced: a Fiber that is destroyed while its turn waits never leaves the turn, so the
  activation never commits or retires.

### Verification

Observed on 2026-11-19 with the repair applied on top of `2bba195`:

- Red, with `2bba195` `src/` and the new tests: seven cases failed for the reported reasons. In the R17 case the
  replacement's cache was cleared (0 files). In the eviction case the replacement was dropped. In the unheld-instance
  case (R22) the replacement's cache was cleared. In the R18 case no `ActorBusy` was raised, and the hook ran again. In
  the nested-busy case the callback answered `503` instead of `500`, and in the `onActivation()` case `503` instead of
  `404`. In the R21 case no `ActorBusy` was raised, and a second instance was activated. The R19 eviction case and the
  R23 case passed at `2bba195` as guards. Red against `e113fde` is not practical, because the tests use `ActorBusy`
  and `deactivateAddressed()`, which do not exist there.
- Mutations, each restored and confirmed with `cmp`, failed the named tests. The mutations were: removing the
  activation from the map before clearing; clearing again from a retiring activation; evicting inside the commit's
  `try`; dropping the loan check in `ActorCallbacks`; passing `ActorBusy` through from the hook; not holding the key
  during activation; admitting turns while `Committing`; ignoring a deactivation requested while `Committing`; and
  clearing an unheld key without exclusive ownership.
- Green: `HostedActorIdentityTest` passed 50 tests with 393 assertions. With `ReferenceScopeTest` and
  `ActorLifecycleTest` it passed 66 tests with 430 assertions. The focused filter
  `/Actor|Callback|Cache|Laravel|Symfony|AppHandler|ObjectFactory|ReferenceScope/` passed 536 tests with 1,943
  assertions. Full PHPUnit (`composer test`) passed 1,256 tests with 5,061 assertions and 27 PHPUnit notices, the
  same notices as at the base.
- Pinned `composer lint` and `composer analyze` (mago 1.44.0) report no issues, `vendor/bin/mago fmt --check`
  reports all files formatted, and `git diff --check` is clean. `ActorRuntime` carries a new
  `@mago-expect lint:kan-defect`, as other lifecycle classes do.
- Not checked: native integration and CI on this commit. No Docker was available, and the branch was not pushed.
  The Fiber schedules are covered only by unit tests.

## Fresh review round 1 repair

Recorded 2026-11-19. Base `2e78910e4376d12a3030250ee10e14bb3a243baa`, which passed both GitHub workflows and the native
actor smoke test (coordinator). Fresh review round 1 accepted 011-R23 and found that 011-R17 to 011-R22 still fail on
some schedules. It added 011-R24 (must fix) and 011-R25 (should fix). The repair replaces per-schedule patches with
three ownership records in `ActorRuntime`, each guarded synchronously between its check and its change:

- An activation reservation (`Internal\ActivationReservation`) per key while the actor is built and `onActivation()`
  runs. It holds the instance once the factory produced it. It refuses turns and deactivations of the key. It replaces
  the activation half of the former `heldKeys`.
- An eviction claim (`evicting`) per vacant key while the cache of an instance the runtime does not hold, or no longer
  holds, is cleared. It replaces the other half of `heldKeys`.
- A pending-deactivation record (`Internal\PendingDeactivation`) per deactivation that runs `onDeactivation()` outside
  a turn. It is registered before the hook can wait and removed when the deactivation ends. Every cache clearing of a
  key (retirement, vacant-key clearing, or the clearing after a failed activation) marks the records of that key first.
  Only running deactivations keep a record, so nothing accumulates per key.

### Findings and dispositions

- 011-R17 and 011-R22 (must fix). A deactivation whose hook returned after another deactivation had already cleared
  the key and removed the activation found the key vacant and cleared it a second time. This happened with two direct
  deactivations, or a direct one and the deactivate callback, of an owned activation, and with two deactivations of a
  vacant key. While clearing, it also refused turns again. Repaired: the finalizer first checks its own record. When
  any operation cleared the key's cache since the hook began, the finalizer leaves the key alone. A replacement that
  is live by then is kept (011-R1), as before. The path where eviction fails after the commit is unchanged. Tests:
  `testADeactivationWhoseHookReturnsAfterAnotherClearedTheActivationLeavesTheKeyAlone` covers direct and callback,
  during and after clearing. `testADeactivationOfAnUnheldInstanceLeavesTheKeyAloneOnceAnotherClearedIt` covers during
  and after clearing.
- 011-R24 (must fix). A deactivation of an instance the runtime does not hold found the vacant key when it began and
  waited in its hook. An activation of that key then began and waited. The deactivation saw the key held and returned,
  and when the activation failed, the stale cache remained for the next activation. Repaired: a deactivation that ends
  while the key is reserved for activation defers its clearing to that reservation. A successful activation keeps the
  cache, as for any activation started during such a hook (011-R1), and logs the warning. A failed activation clears
  the cache once, for every deferred deactivation, before it releases the key, and still throws its own `NotFound`
  with the root error as `previous`. A clearing that fails there is logged, and the activation failure is reported.
  Test: `testADeactivationThatEndsWhileTheKeyActivatesLeavesTheCacheToThatActivation` covers success and failure.
- 011-R18 (must fix). One instance was held by `AliasA`, which was retiring, and by `AliasB`, which was idle. An
  unnamed `deactivateActor($instance)` outside a turn found two owners and fell back to the declared type: it ran the
  hook again and cleared `HostedDeclared`. Decision: an instance that several activations hold, including a retiring
  activation or an activating one, is ambiguous. Unless a turn or the addressed callback scope applies, or
  `$actorType` picks exactly one owner, `deactivateActor()` throws `IllegalStateTransition` before the hook runs. The
  message names the owners. The declared-type fallback now applies only to an instance that no activation holds. The
  exact addressed reference, the innermost turn and explicit type selection keep their precedence. A retry once the
  retiring activation is gone finds a single owner. Test:
  `testAnUnnamedDeactivationOfAnInstanceThatSeveralActivationsHoldIsRefused`.
- 011-R19 (must fix). The callback's `$ran` marker treated any `ActorBusy` before its loan ran as its own refusal.
  An example is a `resolveActor()` override that worked and then resolved a busy dependency. Repaired: the callback
  passes an internal `CallbackLoan` as the callable. The base `resolveActor()` records on it the exact `ActorBusy`
  with which its admission refused that loan. It does so only when the reference is the callback's own reference
  object and the loan has not run. The callback answers `503` only for that exception object. Any other `ActorBusy`
  is rethrown and answers `500`. Virtual dispatch and the public signatures are unchanged. A subclass that wraps the
  loan in its own closure gets `500` for every busy refusal. That is the safe side. Tests:
  `testABusyActorThatAResolveActorOverrideResolvesFailsTheCallback`, plus
  `testTheCallbackThroughARuntimeSubclassAnswers503WhenItsOwnCallIsRefused` and the existing 503 and failure-mapping
  tests as guards.
- 011-R21 (must fix). Between the factory and the end of `onActivation()`, the instance had no turn and no owner.
  `deactivateActor($this)` from the hook, or from another Fiber, fell back to the declared type and cleared it.
  Repaired: the reservation holds the instance, so the owner lookup finds the key being activated in any Fiber. Also,
  `onActivation()` runs as the innermost entry of the instance's turn scope. A reused instance therefore addresses the
  key being activated, and not another activation that also holds it. The reserved key refuses the deactivation with
  `ActorBusy`, so the activation fails with `404`. This works for actors with and without helper setup. The scope
  unwinds and the reservation is released in `finally`. Tests:
  `testADeactivationOfItselfThatOnActivationRequestsIsRefusedUnderItsKey` (callback with helpers, and a four-argument
  runtime without helpers), `testADeactivationThatOnActivationRequestsOnAReusedInstanceAddressesTheKeyBeingActivated`,
  and `testADeactivationOfAnInstanceWhileItIsActivatedIsRefused` (own instance: `ActorBusy` under `AliasA`; shared
  instance: ambiguous).
- 011-R20 (should fix). `ActorActivation::leaveTurn()` decremented before it checked, so a call with no running turn
  drove the count negative. Repaired: the outcome is decided before the count changes, and a call with no running turn
  throws `IllegalStateTransition`. Tests: `ActorActivationTest` (two cases).
- 011-R25 (should fix). A host `ActorConfig` whose `getActorClass()` throws escaped `resolveActor()` raw. The base
  mapped it to `NotFound`. Repaired: the registration lookup maps any failure other than `NotFound` to `NotFound`,
  logged as before. It runs before admission, so a real `ActorBusy` stays separate. 011-R12 still validates before an
  activation is reused. Test: `testAConfigurationLookupThatFailsIsNotFound`, before activation and on reuse.
- 011-R23: accepted by the review, unchanged.

### Remaining decided gaps

These are unchanged from the renewed review round 3 list. They are outside this spec's scope: the nested `NotFound`
mapping, a hook that runs once per overlapping deactivation, the call that fails when eviction after a commit fails,
and a destroyed Fiber that never leaves its turn. Also:

- The ambiguity rejection (011-R18) is a behavior change for a factory that reuses one instance across live
  activations and an untyped `deactivateActor()` outside a turn. Before, such a call cleared the declared type. Now it
  throws.
- A `resolveActor()` override that admits the callback's own call only after its own work, and is then refused,
  still answers `503`. The work of an override is its own responsibility. Only refusals it did not cause are
  distinguished.

### Verification

Observed on 2026-11-19 with the repair applied on top of `2e78910`:

- Red, with `2e78910` `src/` and the new tests: 11 `HostedActorIdentityTest` cases failed, and one raised an error.
  The R17 cases (direct and callback, after clearing) and the R22 case (after clearing) did not end when their hook
  returned: the first deactivation waited in a second clearing of the vacant key. In the R24 failure case the failed
  activation cleared nothing, so no clearing refused the next turn. In the R18 case no exception was raised. In the R21
  cases no refusal was raised: the callback case answered `200` instead of `404`, and the reused-instance case
  activated instead of failing. The R19 override case answered `503` instead of `500`. The R25 case raised the raw
  `RuntimeException`. Both `ActorActivationTest` cases failed, because `leaveTurn()` was accepted with no running turn.
  The during-clearing variants, the R24 success case and the subclass `503` case passed at `2e78910` as guards.
- Mutations, each restored and confirmed with `cmp`, failed the named tests. Ignoring the pending-deactivation record
  failed the after-clearing cases and the existing unheld case. Not deferring to the reservation failed the R24
  failure case. Running `onActivation()` outside the turn scope failed the reused-instance R21 case. Leaving
  reservations out of the owner lookup failed both other-Fiber R21 cases. Removing the `leaveTurn()` guard failed both
  `ActorActivationTest` cases.
- Green: `HostedActorIdentityTest` passed 67 tests and `ActorActivationTest` passed 2. The focused filter
  `/Actor|Callback|Cache|Laravel|Symfony|AppHandler|ObjectFactory|ReferenceScope/` passed 555 tests with 2,147
  assertions. Full PHPUnit (`composer test`) passed 1,275 tests with 5,265 assertions and 27 PHPUnit notices, the
  same notices as at the base.
- Pinned `composer lint` and `composer analyze` (mago 1.44.0) report no issues. `vendor/bin/mago fmt --check` reports
  all files formatted, and `git diff --check` is clean.
- Not checked: native integration and CI on this commit. The branch was not pushed. The Fiber schedules are covered
  only by unit tests.

## Fresh review round 2 repair

Recorded 2026-11-19. Base `1f95af30d7b6bfb37363471ed0565e9e8cc57b5e`, which passed both GitHub workflows and the
native actor smoke test (coordinator). Fresh review round 2 found six findings. Each was confirmed by a failing test
or, for 011-R27 and 011-R28, by inspection, before the repair.

### Findings and dispositions

- 011-R18 (must fix). One instance was held by `AliasA`, which was retiring, and by `AliasB`, which was idle.
  `deactivateActor($instance, 'HostedDeclared')` filtered the two owners to none and fell back to the declared type:
  it ran the hook and cleared `HostedDeclared`. Repaired: `ownerOf()` returns the single holder whatever `$actorType`
  names, as before. Of several holders, `$actorType` must pick exactly one. Picking none or several throws
  `IllegalStateTransition` before the hook runs. The addressed callback reference and the innermost turn still come
  first, and a named type that picks exactly one owner still selects it. Test:
  `testADeactivationNamingATypeThatNoneOfTheInstancesActivationsHasIsRefused`.
- 011-R26 (must fix). The owner lookup found no holder, and `deactivateActor()` then called the actor's own
  `getId()` and `getType()`, which can wait on a Fiber. A factory that hands out the same instance could give it to an
  activation meanwhile. The call then routed to the declared type. Repaired: `ownerOf()` runs again once both getters
  returned, immediately before the declared-type fallback. A reserved or retiring owner refuses the call with
  `ActorBusy`, and an idle owner is deactivated. One function serves both checks. Test:
  `testADeactivationAddressesTheActivationThatTookTheInstanceWhileItsTypeWasAskedFor` (reserved, idle, retiring).
- 011-R24 (must fix). The failure diagnostics of an activation ran before the deferred clearing and could throw or
  wait. A logger that threw on `critical` skipped the clearing and replaced the `NotFound`. A logger that threw on
  `error`, after a failed clearing, also replaced it. Repaired: a failed activation first clears the cache that a
  deactivation left to it, while the key is still reserved. That clearing never throws to the caller. The key is
  released next, and only then is the failure logged. Logging goes through `diagnose()`, which drops what the logger
  throws, so the call always reports the activation's `NotFound` with the root error as `previous`. A deactivation
  that ends while the logger waits finds the key vacant and clears it itself, once. A deferral cannot arrive during the
  clearing: it claims every pending deactivation of the key first, and the reserved key refuses new ones. The same
  `diagnose()` covers the `critical` record of an unregistered type and of an id that is not valid UTF-8. Decision:
  a logger failure while it records a failure is dropped, because the failure being recorded is what the caller must
  get. The success-path warning, logged while the key is reserved, is unchanged. A logger that throws there fails the
  activation, which then clears the deferred cache consistently. Tests:
  `testAFailedActivationClearsTheCacheLeftToItAndReportsItsFailureWhenTheLoggerThrows` (cleared, and clearing failed)
  and `testADeactivationThatEndsWhileAFailedActivationIsLoggedClearsTheCacheOnce`. The second one passed at `1f95af3`
  as well and guards the ordering.
- 011-R19 (must fix). The admission refusal was attributed by a `catch` around all of `resolveActivation()`. An
  `ActorBusy` that a logger raised while it recorded a failed activation, for example because it called another busy
  actor, was tagged as the callback's own refusal and answered `503`. Repaired: `assertAvailable()` records the refusal
  on the callback's `CallbackLoan` where it throws it. Nothing else is tagged. Virtual `resolveActor()` dispatch, the
  reference-object identity check and the other failure mappings are unchanged. Test:
  `testABusyCallThatTheLoggerMakesWhileAnActivationFailsIsNotTheCallbacksRefusal` (`404`, was `503`). Kept as
  documented: the runtime vouches only for the base admission of the callback's own reference and loan before the loan
  runs. Work that an override does before it passes the call on, or while it propagates the refusal, is the override's
  own retry responsibility. An override that wraps the loan gets `500` for every refusal. The actor guide states this.
- 011-R27 (should fix). The ownership records used nullable fields and booleans as state. Repaired with enums and an
  exact variant, each guarding its transitions:
  - `ActivationReservation::$instance` is `Actor|ReservedInstance`: `Building` until `hold()`, which accepts one
    instance only. `$cache` is `ReservedCache`: `Kept`, or `ClearedIfActivationFails` once a deactivation deferred to
    it.
  - `PendingDeactivation::$clearing` is `PendingClearing`. It is `Unclaimed` while the hook runs, and `Claimed` once
    another operation took over the clearing. The claim stands whether that clearing succeeds, waits or throws.
    `Completed` follows when the deactivation ended, and no transition follows it.
  - `CallbackLoan` holds `LoanPhase|ActorBusy`: `Waiting`, `Invoked`, or the exact `ActorBusy` of the base refusal.
    A refusal after the loan ran is ignored. A later refusal before it ran replaces the earlier one.
  Test: `ActorRuntimeRecordsTest` (three cases).
- 011-R28 (should fix, test gap). Two deactivations of `AliasA` overlap. The second one's clearing throws while the
  first one's hook still waits. A replacement then activates and writes its cache, and the first hook resumes and
  throws. Verified: each caller gets its own error, the clearing is attempted once, and the replacement keeps its
  activation and its cache. This holds both for an idle activation and for a vacant key. Test:
  `testAClearingThatFailsWhileAnotherDeactivationWaitsReportsEachFailureToItsOwnCaller`. It passed at `1f95af3` too.
  There, the replacement is live when the first hook ends, so the 011-R1 rule keeps it. The claim itself is guarded by
  the existing after-clearing tests. The existing success and both-order tests pass unchanged.

### Remaining decided gaps

The list of the fresh review round 1 section stands. Also, a logger that throws while it records a failure loses that
record. A logger that throws on the success-path warning of an activation fails that activation.

### Verification

Observed on 2026-11-19 with the repair applied on top of `1f95af3`:

- Red, with `1f95af3` `src/` and the new tests: 7 of 10 new `HostedActorIdentityTest` cases failed. The R18 case
  raised no exception. All three R26 cases deactivated `HostedDeclared` and cleared its cache. Both R24 logger cases
  ended with the logger's `RuntimeException` instead of `NotFound`. The R19 case answered `503 ERR_ACTOR_BUSY`
  instead of `404`. The R28 cases and the waiting-logger case passed as guards.
- Mutations, each restored and confirmed with `cmp`, failed the named tests. The mutations were: no owner recheck
  after the getters (all three R26 cases); falling back when a named type picks no owner (R18); a `diagnose()` that
  rethrows (both R24 logger cases and R19); logging while the key is still reserved (the waiting-logger case);
  ignoring the claim in the finalizer (the four existing after-clearing cases); and no refusal recorded by
  `assertAvailable()` (both `503` cases).
- Green: `HostedActorIdentityTest` passed 77 tests with 723 assertions. `ActorRuntimeRecordsTest` and
  `ActorActivationTest` passed 5 tests with 22 assertions. The focused filter
  `/Actor|Callback|Cache|Laravel|Symfony|AppHandler|ObjectFactory|ReferenceScope/` passed 568 tests with 2,295
  assertions. Full PHPUnit (`composer test`) passed 1,288 tests with 5,413 assertions and 27 PHPUnit notices, the same
  notices as at the base.
- Pinned `composer lint` and `composer analyze` (mago 1.44.0) report no issues. `vendor/bin/mago fmt --check` reports
  all files formatted, and `git diff --check` is clean. `diagnose()` carries a `@mago-expect
  lint:no-empty-catch-clause` with its reason.
- Not checked: native integration and CI on this commit. The branch was not pushed. The Fiber schedules are covered
  only by unit tests.

## Fresh review round 3

Sol reviewed `c64e3941eb21c80baafe315ea7b53cce1dece552` against `e113fde46b8d16ec31f589c81e2763356797a98a`.
The verdict was conditional approval with three should-fix findings, all confined to test coverage.

- R19 checks the exact exception passed with a distinct reference object holding the same actor address. Removing
  the reference identity guard fails the assertion.
- R24 checks the clear count and cache contents while the logger remains suspended. Holding the reservation until
  logging returns fails that assertion.
- R28 tests both resumption orders on an idle activation and a vacant key. When the waiting hook resumes before a
  replacement arrives, moving the cleanup claim after the clear produces two attempts and fails both new cases.

Sol independently rechecked the test and work-document delta at `df8f03c91f5170331673f10f4097211ad2be31ed`,
confirmed that all three conditions were satisfied, and approved both tickets. The production code is identical to
the whole-spec review revision.

The test changes passed 1,290 tests and 5,440 assertions with the same 27 PHPUnit notices. Pinned lint, analysis,
formatting and the diff check passed. The three mutations ran with temporary source copies.

At `c64e394`, both GitHub workflows passed, including 38 integration tests with 178 assertions. A native Dapr 1.19
smoke run confirmed timers use each registered alias, DELETE clears the addressed cache, pending deletes read as
absent, and an invalid UTF-8 ID receives 404. The overlapping Fiber schedules run in PHPUnit.
[All Tests](https://github.com/jochenmanz/dapr-php-sdk/actions/runs/44593168352) ·
[Integration Tests](https://github.com/jochenmanz/dapr-php-sdk/actions/runs/44593167997)
