# 011/02 Initialize hosted timer and reminder helpers

[Spec](../spec.md). Depends on [011/01](01-use-registered-cache-identity.md).

Make the SDK-provided actor helpers usable before the hosted activation hook runs. Use the inbound actor reference for helper requests. Preserve the public `Actor` interface, custom implementations, and existing proxy initialization.

Drive a registered aliased actor through the PSR app handler and have `onActivation()` use a timer or reminder helper. Assert the outbound request addresses that registered alias and ID. Verify standalone hosting and the framework wiring seams that construct the runtime. Complete when the default host can run the documented helper path and proxy and custom-actor behavior still pass.

## Execution record

Implemented 2026-11-19 on `fix/actor-state-and-hosted-identity`, base `e113fde46b8d16ec31f589c81e2763356797a98a`,
together with 011/01. See the spec's compatibility decisions.

`ActorRuntime` takes an optional `ActorHandler`. After the object factory builds an actor and before
`onActivation()`, the runtime calls the `ActorTrait` `init()` with that handler and the inbound reference.
`DaprAppBuilder` passes its handler. The Laravel and Symfony containers autowire theirs. `ActorProxy` is unchanged.

Red, observed with `src/` stashed. Each test failed because activation failed with `404 ERR_ACTOR_NOT_FOUND`:

- `HostedActorIdentityTest::testATimerCreatedInOnActivationAddressesTheRegisteredAliasAndId` uses `DaprAppBuilder`.
- `HostedActorIdentityTest::testAnActorThatUsesActorTraitItselfGetsTheHelpersBeforeActivation` uses a custom `Actor`
  with `ActorTrait`.
- `SymfonyActorWiringTest::testTheHostedRuntimeGivesOnActivationTimersTheRegisteredAliasAndId` uses a dumped
  `DaprExtension` container and its `DaprAppHandler`.
- `LaravelHostedActorTest::testTheHostedRuntimeGivesOnActivationRemindersTheRegisteredAliasAndId` uses Testbench,
  `DaprServiceProvider` and the HTTP kernel.

Green: all four pass. Each test asserts that the first outbound request is a `POST` to
`/v1.0/actors/{registered alias}/{id}/timers/...` or `/reminders/...`, and that the method answers. The framework
tests replace only `SidecarTransport` with a recorder, so the containers' own `ActorHandler` and `ActorRuntime` are
used.

Guard: `HostedActorIdentityTest::testAnUnrelatedInitMethodOfACustomActorIsNotCalled` asserts that a custom `Actor`
without `ActorTrait` keeps its own `init()` uncalled.

Not checked: native integration (`composer integration-tests`), as for 011/01. The frameworkless example host is not
exercised with a helper call, because example changes were out of scope. It is built through `DaprAppBuilder`, which
the first test covers.

## Round 1 repair (011-R2, 011-R3)

Acceptance: a handler a custom `ObjectFactory` bound through `ActorTrait::init()` is kept, and the registered inbound
reference replaces the factory's reference. Unbound helpers get the host handler before `onActivation()`. An actor
that overrides `init()`, also while keeping the trait method under an alias, has neither method called.

Implemented on top of `49496cb23c55ef63aa3ae9d01de7b1cf496044b9`. After the file and line check, `initHelpers()` reads
whether the trait's `actorHandler` property of the using class is initialized. If it is, the runtime writes only the
trait's `reference` property. Otherwise it calls the trait's `init()` with the host handler, when it has one.

Red, observed with only the tests applied: `testAHandlerTheObjectFactoryBoundIsKeptAndAddressesTheRegisteredAliasAndId`
answered 500 because the timer went through the host handler, whose mock queue held only the commit response.

Green: the test builds the app with `DaprAppBuilder::objectFactory()` and a factory that calls `init()` with a custom
handler on its own recording stack and the reference `FactoryType/factory-id`. The custom stack records exactly one
`POST /v1.0/actors/AliasA/{id}/timers/tick`. The host stack records only the state commit to
`/v1.0/actors/AliasA/{id}/state`.

011-R3: `testAnActorThatOverridesTheTraitInitIsLeftToSetUpItsOwnHelpers` uses `HostedOverriddenInitActor`, which
declares `init(mixed ...)` and keeps the trait method as `sdkInit`. Its own `init()` is not called, and its helpers stay
unbound. This passed before the repair as well; it guards the file and line check. Removing that check failed it and
`testAnUnrelatedInitMethodOfACustomActorIsNotCalled`. `docs/actors.md` states that such an actor sets up its helpers
itself or through its factory.

Regressions: the Symfony and Laravel hosted tests, `ActorTraitTest`, and the `ActorProxy` cases in `ActorTest`,
`LaravelProviderTest` and `SymfonyBundleTest` pass unchanged, within the focused run of 498 tests.

## Round 2 repair (011-R6, 011-R7)

Implemented on top of `321fd2a75ac8b4ee66674b209137701f603a6ec0`. `initHelpers()` now only binds the host handler when
the trait's handler is unbound. `withHelperReference()` sets the trait's `reference` for `onActivation()` and for each
turn, keyed per instance in a `WeakMap`. When a scope ends, it restores the innermost remaining scope on that instance,
if one remains. A non-reused instance therefore keeps its inbound reference, as before.

Red, observed with base `src/` and the new test:
`testHelpersOfAnInstanceTheFactoryReusesAddressTheTurnTheyRunIn`. A `HostedReusingFactory` hands one instance to
`AliasA` and `AliasB`, and `PUT AliasA/.../timers` runs a nested `PUT AliasB/.../timers` between its two timers. The
last timer went to `/v1.0/actors/AliasB/{id}/timers/after` instead of `AliasA`. Green: the six timer requests address
`AliasA` tick and before, `AliasB` tick, before and after, then `AliasA` after. Removing the restore of the enclosing
scope failed this test.

011-R7: the `ActorRuntime` constructor docblock and `docs/actors.md` now state that four-argument construction leaves
only unbound helpers uninitialized. A handler the factory bound addresses the inbound reference.
`testAFourArgumentRuntimeKeepsTheHandlerTheFactoryBoundAndAddressesTheRegisteredAliasAndId` covers that path. It
passes at the base as well; it pins existing behavior.

We kept the factory's behavior. A scope mechanism is proportionate here: two private methods and one `WeakMap`.

## Round 3 repair (011-R6, 011-R8)

Acceptance: see the spec's round 3 section and its compatibility decisions. Implemented on top of
`25c0b29feaeb0adc27f9d46b0517478fd8a16c2b`.

011-R6: `initHelpers()` binds the handler as before, writes the trait's `reference` once per activation, and installs
one `ReferenceScope` per instance in the trait's new `helperReferenceScope` property. An instance the factory hands
out again keeps its scope. `withHelperReference()` runs each activation hook and turn inside that scope, found
through a `WeakMap` without reflection. `ActorTrait::getActorReference()` answers the scope's reference for the
current Fiber, or else `reference`. 011-R8: `deactivateUnder()` runs `onDeactivation()` inside the scope of the
reference it deactivates, on both paths.

Red, observed with base `src/` and the new tests:

- `testATurnResumedInItsFiberAddressesItsOwnAliasWhileAnotherTurnOnTheInstanceWaits`: turns on `AliasA` and `AliasB`
  of one reused instance each suspend in their own Fiber, then create a timer. The `AliasA` timer went to
  `/v1.0/actors/AliasB/{id}/timers/earlier`.
- `testDeactivatingTheIdleAliasOfAReusedInstanceScopesItsHelpersToThatAlias`, both data sets (outside any turn, and
  inside a turn on `AliasB` that creates a timer afterwards): `deactivateActor($actor, 'AliasA')` on the idle `AliasA`
  sent the `onDeactivation()` timer to `/v1.0/actors/AliasB/{id}/timers/deactivate`.

Green: all pass. Inside the `AliasB` turn, the timer after the deactivation still addresses `AliasB`.
`testHelpersAddressTheEnclosingTurnAgainAfterANestedTurnOnTheInstanceThrows` and the round 2 nested-return test pass
before and after. `ReferenceScopeTest` covers nesting, unwinding on throw and Fiber isolation of the type itself. The
prebound-handler, four-argument, custom `init()`, `ActorTraitTest` and proxy cases pass unchanged in the full run.

Mutation checks: a `ReferenceScope` that ignores the Fiber failed the R6 test and the Fiber `ReferenceScopeTest` case.
Running `onDeactivation()` outside the helper scope failed both R8 cases. Both reverted and confirmed with `cmp`.

Not checked: native integration and CI.

## Round 4 repair (011-R9)

Supersedes the round 3 note that `initHelpers()` installs the scope in the trait's `helperReferenceScope` property.
That property is removed. `initHelpers()` registers the instance in the internal `HelperReferences` weak registry,
and `ActorTrait::getActorReference()` reads the scope from it, so a clone that a factory makes of a set-up instance
does not share the original's scope. See the spec's round 4 section.

Red, with base `src/`: in `testTheHelpersOfAnInstanceAndOfItsCloneEachAddressTheirOwnTurn`, a `HostedReusingFactory`
in cloning mode hands `AliasB` a clone of the `AliasA` instance. A timer of the original inside the nested `AliasB`
turn went to `/v1.0/actors/AliasB/{id}/timers/original`. The fixture `tests/Fixtures/HostedPropertyNameActor.php`
declares `private array $helperReferenceScope` and failed to compose. Green: the original addresses `AliasA` before,
inside and after the nested turn, and the clone addresses `AliasB`. The fixture activates, its `onActivation()`
reminder addresses `PropertyName/{id}`, and its property keeps its own value.

## Author audit (011-R21, 011-R19)

Acceptance and evidence: see the spec's renewed review round 3 section. Implemented on top of
`2bba195cf7032cb8b7bc77fc2e4ee33ee4a99e66`.

011-R21: this ticket lets `onActivation()` create timers and reminders through the sidecar, and such a call can wait
on a Fiber. While it waited, a turn on the same key activated a second instance. `resolveActivation()` now holds the
key while it builds and activates the actor, and refuses turns and deactivations for it with `ActorBusy`.
`testATurnThatArrivesWhileItsActorActivatesIsRefused` was red with `2bba195` `src/`: no refusal, and a second
activation. Green: refused, one activation, and the retry runs on it.

011-R19: an `ActorBusy` that `onActivation()` raises fails the activation with `404 ERR_ACTOR_NOT_FOUND`, like any
other hook failure. `testABusyCallThatOnActivationMakesFailsTheActivation` answered `503` with `2bba195` `src/`.

Not checked: native integration and CI.

## Fresh review round 1 repair (011-R21)

See the spec's fresh review round 1 section. `onActivation()` now runs as the innermost entry of the instance's turn
scope, next to the helper scope that this ticket added. The activation reservation holds the instance from the moment
the factory produced it. A `deactivateActor($this)` from the hook therefore addresses the key being activated, with or
without helper setup, and is refused there. The helper reference during `onActivation()` is unchanged. The timer and
reminder tests of this ticket pass unchanged.

## Fresh review round 2 repair (011-R24)

See the spec's fresh review round 2 section. An `onActivation()` that fails, also after a timer or reminder call
through the helpers, answers `404` with its own error as the cause even when the logger throws or waits while it
records the failure. The cache that a deactivation left to the activation is cleared before the failure is logged.
The helper setup and the timer and reminder tests of this ticket are unchanged.

## Fresh review round 3 coverage

The R24 test checks that the stale cache is already gone while the activation failure logger is suspended. It
fails if logging holds the reservation and defers the clear. The native Dapr smoke run verified that timers use the
registered alias. See the spec for the exact revision and workflow results.

Sol approved the final test changes and closed R24 at `df8f03c91f5170331673f10f4097211ad2be31ed`.
