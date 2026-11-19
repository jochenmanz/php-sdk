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
`51e2251`, which changes no PHP). Awaiting whole-spec review round 3. Each ticket's execution record holds its evidence.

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
  reference from a scope keyed by the actor instance. The scope ends when the call returns or throws, applies to no
  other instance, and is ignored when the override passes another type.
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
