# Centralize actor key ownership

**Status:** Next implementation priority. Paused until the user resumes work with more usage.

Draft recorded on 2026-11-19 after spec 011 shipped at `fb747b4`. [Shipped spec 011](../011-hosted-actor-identity/spec.md) · [Design draft and evidence](brainstorm.md)

## Outcome

Give each actor key one authoritative lifecycle record. Admission, activation, settlement, and cache cleanup change that record synchronously without running hooks, calling adapters, or logging. Effects that can suspend run outside the transition and carry a generation-bound ticket. After an effect resumes, its ticket determines whether it can still update the record. This prevents an old operation from clearing a replacement's cache or releasing a key while another operation still owns it.

## Implementation order

1. Start with a small, deterministic Fiber schedule harness against the merged runtime. Replay the known schedules for lost writes during settlement, duplicate cache clearing, and abandoned Fibers. Record which cases already pass and which reproduce an open gap. Run each schedule with controlled seams and verify that the harness can detect a deliberately broken guard.
2. Define and test the ledger transitions before wiring them into `ActorRuntime`. Give rollback exclusive ownership of shared state. Cover a cache reset that suspends while another Fiber attempts to enter or finish a turn. Keep a nested loan's return distinct from acknowledgement of the enclosing transaction.
3. Specify and test cancellation during activation, active turns, commit and rollback, and cache clearing. Give every ticket an exit path that needs no suspending work during Fiber destruction. If a commit might have reached the sidecar without a known acknowledgement, preserve that uncertainty and prevent the next activation from reading stale cache. Cover successful recovery and cleanup failure.
4. Migrate the runtime in reviewable slices. Demonstrate that no new turn can mutate state during settlement, one operation owns each cleanup, and a late completion cannot evict a replacement. Keep regression coverage for registered aliases, raw actor IDs, helper binding, reentrancy, and callback error attribution. Run the actor, framework, and GitHub integration suites before delivery.

## Compatibility decisions

The preferred factory contract is a fresh actor instance for each activation, including successive activations. Rebinding timer and reminder helpers cannot rebind constructor-injected actor state. Before wiring this rule into the runtime, specify the failure and migration behavior for custom factories and singleton container bindings. Preserve public signatures and virtual callback dispatch.

Keep public behavior changes independently reviewable. In particular, committing writes from direct deactivation hooks, suppressing duplicate hooks, refusing admission during an unowned hook, changing the HTTP outcome after post-commit cleanup failure, and remapping nested errors each need an explicit disposition before the slice that would change them. The [brainstorm's open decisions](brainstorm.md#open-decisions-for-the-user) retain the proposed options.
