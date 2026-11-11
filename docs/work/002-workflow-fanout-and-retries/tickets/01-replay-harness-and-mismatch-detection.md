# 01 Replay harness and replay mismatch detection

Spec: [B8](../spec.md#b8-replay-mismatch-detection), [B9](../spec.md#b9-determinism-rules),
completion criteria 2 (the harness itself) and 4, and the B8 line of B10's Upgrading entry.

Depends on: nothing. Every later ticket uses the harness from this ticket for its replay tests.

## Outcome

Two things land together:

- **Harness.** A reusable test harness drives `OrchestrationExecutor` turn by turn the way the sidecar does.
- **Mismatch detection.** The executor detects when replay allocates an existing sequence ID to a different kind or
  name, and throws `NonDeterministicWorkflowException` instead of silently suppressing the action.

## Contracts

- `Dapr\Workflow\Runtime\NonDeterministicWorkflowException`. Its message names the sequence ID, the kind and name
  that history recorded, and the kind and name the code produced.
- Kinds: activity (with name), child workflow (with name), timer. Every timer origin is the same kind.
  - Activity names come from the history array's `name`, which the worker already maps.
  - For `childWorkflowInstanceCreated`, the worker must also map `name`, so the converted history carries it.
  - A history event without a name, as in older hand-written test histories, matches on kind only.
- The harness API, location and naming are the author's choice. It must be able to:
  - turn the executor's actions into the matching scheduled history events;
  - append scripted completions, failures, timer fires, raised events and `workflowStarted` timestamps per turn;
  - assert, for every turn *k*, the two replay properties defined under "Turn and prefix definitions" in spec
    completion criterion 2:
    - the history prefix *H<sub>k</sub>* (history after the turn, including the scheduled events recorded for its
      actions), executed with no new events, emits nothing except the turn's terminal `completeOrchestration` and
      produces the same orchestrator-visible values;
    - the input prefix *I<sub>k</sub>* (the same history without the scheduled events of turn *k*, and without any
      later turn), executed with no new events, emits exactly the turn's actions.

## Acceptance

- An orchestrator that uses only today's APIs emits exactly the same actions as on `b294b8a` for every history
  in `tests/OrchestrationExecutorTest.php`.
- The harness, run over existing patterns (sequential activities, timer, event with timeout, child workflow,
  suspend/resume), passes the replay assertions.
- Each of these fails with `NonDeterministicWorkflowException`:
  - a history with a timer at ID 1 replayed against code that calls an activity first;
  - an activity name change;
  - a child workflow replaced by an activity.
- The exception propagates out of `execute()`. The worker's existing catch reports a failed orchestration; a worker
  test checks the failure details' `errorType`.
- `readme.md` → Upgrading → Changed behaviour gains the B8 entry: in-flight instances whose code changed incompatibly
  now fail instead of continuing with wrong results.

## Verification

- Unit: the new mismatch and harness tests, plus the full suite `vendor/bin/phpunit -c phpunit.xml --no-coverage`.
  `composer lint` and `composer analyze` report no new findings.
- CI-only: nothing new. Existing workflow integration tests must stay green, which shows that real daprd histories do
  not trip the detector, including `childWorkflowInstanceCreated` name mapping.

## Done when

The detector and the harness are merged in one commit, the suite is green, and the Upgrading line is present.
