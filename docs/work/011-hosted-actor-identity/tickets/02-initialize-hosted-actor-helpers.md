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
