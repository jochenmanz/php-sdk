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
