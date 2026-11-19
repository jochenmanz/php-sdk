# Carry the registered actor identity through activation

Audit follow-up on 2026-11-19 at `cb4e017c82fa809428027185bbac8976149e16dd`. No work-item dependencies. [Original actor callback agreement](https://github.com/jochenmanz/dapr-php-sdk/blob/5f60224/docs/work/001-app-callback-handler/spec.md)

The hosted runtime constructs an actor and calls `onActivation()` before binding the handler and reference used by the SDK's timer and reminder helpers. Proxy creation initializes those fields. Deactivation also looks up the active instance by the callback alias but can clear the cache under the actor's declared type. [ActorRuntime](../../../src/Actors/ActorRuntime.php) · [ActorTrait](../../../src/Actors/ActorTrait.php) · [ActorProxy](../../../src/Actors/ActorProxy.php)

Carry the incoming actor reference through state, helper calls, and cache cleanup. Initialize the SDK-provided helpers before the activation hook. Keep external `Actor` implementations and custom object factories compatible. Preserve proxy setup, nested-turn behavior, atomic state commit, and cache cleanup after the final commit.

Verify callback activation for an aliased actor with a timer or reminder call and deactivation that clears only the intended cache namespace.

- [011/01 Use the registered identity for deactivation](tickets/01-use-registered-cache-identity.md)
- [011/02 Initialize hosted timer and reminder helpers](tickets/02-initialize-hosted-actor-helpers.md)

Status: both tickets implemented in `65a9f7f1bda5cd699a979444231f6897cc7ff11c` against base
`e113fde46b8d16ec31f589c81e2763356797a98a`. Whole-spec review round 1 accepted four findings (011-R1 to 011-R4). All
four are repaired on top of `49496cb23c55ef63aa3ae9d01de7b1cf496044b9`. Awaiting whole-spec review round 2. Each
ticket's execution record holds its evidence.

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
  four-argument calls still work and keep the old behavior: helpers stay uninitialized. `DaprAppBuilder` passes its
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
- `ActorRuntime::deactivateAddressed(ActorReference $reference, Actor $actor)` is new, public and marked `@internal`.
  The deactivate callback calls it with the inbound reference. A subclass that overrides `deactivateActor()` is no
  longer called by the deactivate callback.
- `ActorRuntime` carries a `@mago-expect lint:too-many-methods` for the added entry point.
- An `onActivation()` failure still answers the callback with `404 ERR_ACTOR_NOT_FOUND`, and nothing is activated.
