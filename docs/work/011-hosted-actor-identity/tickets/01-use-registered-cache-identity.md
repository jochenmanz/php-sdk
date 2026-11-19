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
