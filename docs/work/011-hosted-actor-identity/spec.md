# Carry the registered actor identity through activation

Audit follow-up on 2026-11-19 at `cb4e017c82fa809428027185bbac8976149e16dd`. No work-item dependencies. [Original actor callback agreement](https://github.com/jochenmanz/dapr-php-sdk/blob/5f60224/docs/work/001-app-callback-handler/spec.md)

The hosted runtime constructs an actor and calls `onActivation()` before binding the handler and reference used by the SDK's timer and reminder helpers. Proxy creation initializes those fields. Deactivation also looks up the active instance by the callback alias but can clear the cache under the actor's declared type. [ActorRuntime](../../../src/Actors/ActorRuntime.php) · [ActorTrait](../../../src/Actors/ActorTrait.php) · [ActorProxy](../../../src/Actors/ActorProxy.php)

Carry the incoming actor reference through state, helper calls, and cache cleanup. Initialize the SDK-provided helpers before the activation hook. Keep external `Actor` implementations and custom object factories compatible. Preserve proxy setup, nested-turn behavior, atomic state commit, and cache cleanup after the final commit.

Verify callback activation for an aliased actor with a timer or reminder call and deactivation that clears only the intended cache namespace.

- [011/01 Use the registered identity for deactivation](tickets/01-use-registered-cache-identity.md)
- [011/02 Initialize hosted timer and reminder helpers](tickets/02-initialize-hosted-actor-helpers.md)

Status: both tickets implemented together and verified locally on 2026-11-19 against base
`e113fde46b8d16ec31f589c81e2763356797a98a`; awaiting independent whole-spec review. Each ticket's execution record
holds its evidence.

Verification: focused actor, cache, lifecycle, callback and bridge tests passed 247 tests with 742 assertions. Full
PHPUnit passed 1,208 tests with 4,680 assertions; its 27 notices are the same as at the base. Mago lint passed. Mago
format reports the same 7 files as at the base, none of them changed here. Mago analyze reports the same 18 findings
as at the base, none in changed files. Live sidecar integration is unverified: no Docker or Dapr CLI was available.

## Compatibility decisions

Recorded 2026-11-19 for the 011 commit on `fix/actor-state-and-hosted-identity`.

- `ActorRuntime::__construct()` takes an optional fifth parameter, `?ActorHandler $actorHandler = null`. Existing
  four-argument calls still work and keep the old behavior: helpers stay uninitialized. `DaprAppBuilder` passes its
  actor handler. The Laravel and Symfony containers autowire their `ActorHandler` service, which carries the shared
  `ReentrancyTokenContext`.
- The runtime calls `init()` only when the actor's `init` method is the `ActorTrait` method itself, checked by its
  file and start line. A custom `Actor` without the trait, or an actor that overrides `init()`, is not called. A
  method-name check alone could call an unrelated `init()`.
- The public `Actor` interface, `ObjectFactory`, `CacheInterface`, `ActorProxy` and the reentrancy wiring are
  unchanged. `ActorActivation` is internal; its constructor now takes the inbound reference, and
  `requestDeactivation()` no longer takes one.
- `deactivateActor()` clears the cache of the reference the runtime activated the actor under. When the runtime holds
  no activation for that key, the cache is cleared under the type the actor declares, as before.
- An `onActivation()` failure still answers the callback with `404 ERR_ACTOR_NOT_FOUND`, and nothing is activated.
