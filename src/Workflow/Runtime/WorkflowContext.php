<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

/**
 * Context provided to workflow orchestrators during execution.
 *
 * This context allows workflows to call activities, create timers,
 * wait for external events, and manage workflow state.
 *
 * DETERMINISM CONTRACT:
 * Orchestrator code MUST be deterministic across replays. The DurableTask runtime
 * re-executes orchestrator functions from scratch on each invocation, replaying
 * completed events inline. Non-deterministic code (time(), random_int(), getenv(),
 * file operations, etc.) will produce different results on replay, breaking the
 * workflow.
 *
 * Use the deterministic alternatives provided by this context:
 * - Use getCurrentDateTime() instead of new \DateTimeImmutable('now') or time()
 * - Use getRandomId() instead of random_int(), uniqid(), or rand()
 * - Never call non-deterministic PHP functions directly in orchestrator code
 *
 * Sequence IDs and composites:
 * - Sequence IDs come only from callActivity(), callChildWorkflow(), createTimer(), a
 *   waitForExternalEvent() with a timeout, completion and retry-chain transitions (a retry takes one
 *   ID for its timer and one for the next attempt). whenAll() and whenAny() allocate none.
 * - When a task is yielded, the executor resolves every task in the yielded tree in ascending
 *   history position, never by array position, iteration of unordered data, wall-clock time or
 *   randomness. Events are claimed in depth-first child order.
 * - All time inputs come from history. Whether an external event was already there when a timed
 *   wait began is decided by history order alone (the event against what history recorded at the
 *   wait's sequence ID), so replays allocate the same IDs.
 * - History only grows: IDs allocated in earlier turns are allocated identically on every replay.
 * - Predicates and orchestrator code must be pure functions of their inputs and of
 *   history-derived values.
 */
// @mago-expect lint:too-many-methods — workflow authoring APIs are exposed through this context
class WorkflowContext
{
    public function __construct(
        private readonly string $instanceId,
        private readonly OrchestrationExecutor $executor,
    ) {}

    /**
     * Get the workflow instance ID.
     */
    public function getInstanceId(): string
    {
        return $this->instanceId;
    }

    /**
     * Get the current deterministic datetime for the orchestrator.
     *
     * During initial execution, returns the current time.
     * During replay, returns the same time that was used during the original execution.
     *
     * Use this instead of new \DateTimeImmutable('now') or time() in orchestrators.
     */
    public function getCurrentDateTime(): \DateTimeImmutable
    {
        return $this->executor->getCurrentDateTime();
    }

    /**
     * Generate a deterministic random ID.
     *
     * Version 2 (the default) produces a distinct ID per call. Version 1 derives the ID from the
     * next task position, so calls without a task scheduled in between repeat it. The version must
     * not change while an execution is in flight: pin it in the workflow input when you change it.
     *
     * Use this instead of uniqid(), random_int(), or rand() in orchestrators.
     *
     * @param string $purpose A label to differentiate random IDs (e.g., 'correlation')
     */
    public function getRandomId(string $purpose = '', int $version = 2): string
    {
        return $this->executor->getRandomId($purpose, $version);
    }

    /**
     * Check if the orchestrator is currently replaying past events.
     *
     * During replay, all completed tasks are resolved inline and the generator
     * advances past them. This flag is true while processing history events.
     */
    public function isReplaying(): bool
    {
        return $this->executor->isReplaying();
    }

    /**
     * Call an activity by name and return its result.
     *
     * Yield the returned task to get the activity's result. A failed activity throws
     * TaskFailedException into the orchestrator.
     *
     * With a retry policy, a failed attempt is retried on a durable timer until an attempt succeeds
     * or the policy gives up, and the task then fails with the last attempt's TaskFailedException.
     * Every attempt shares one task execution ID (ActivityContext::getTaskExecutionId()). Only a
     * yielded task advances: a retrying task that is never awaited makes no further attempts.
     *
     * @param string $name Activity name
     * @param mixed  $input Input to pass to the activity
     * @param ?RetryPolicy $retryPolicy Optional retry policy
     */
    public function callActivity(string $name, mixed $input = null, ?RetryPolicy $retryPolicy = null): Task
    {
        return $this->executor->scheduleTask($name, $input, $retryPolicy);
    }

    /**
     * Call a child workflow and wait for its result.
     *
     * The child instance ID is generated deterministically when omitted. A failed child throws
     * TaskFailedException into the orchestrator.
     *
     * With a retry policy, a failed child is retried as a new child instance on a durable timer
     * until an attempt succeeds or the policy gives up, and the task then fails with the last
     * attempt's TaskFailedException. Without an explicit instance ID every attempt gets its own
     * generated ID. An explicit instance ID is reused by every attempt. Attempts 2 and later link
     * back to the first attempt's instance ID. Only a yielded task advances.
     *
     * @param ?RetryPolicy $retryPolicy Optional retry policy
     */
    public function callChildWorkflow(
        string $name,
        mixed $input = null,
        ?string $instanceId = null,
        ?string $version = null,
        ?RetryPolicy $retryPolicy = null,
    ): Task {
        return $this->executor->scheduleChildWorkflow($name, $input, $instanceId, $version, $retryPolicy);
    }

    /**
     * Create a timer, like the JS SDK's `createTimer(fireAt | seconds)`. Yield it to wait.
     *
     * @param int|float|\DateInterval|\DateTimeInterface $delay seconds (fractions allowed) or an interval, both counted
     *                                                       from {@see getCurrentDateTime()}, or the time to fire at.
     *                                                       Never derive it from the wall clock: replays must compute
     *                                                       the same value.
     */
    public function createTimer(int|float|\DateInterval|\DateTimeInterface $delay): Task
    {
        $now = $this->executor->getCurrentDateTime();
        $fireAt = match (true) {
            $delay instanceof \DateTimeInterface => \DateTimeImmutable::createFromInterface($delay),
            $delay instanceof \DateInterval => $now->add($delay),
            default => $now->modify(sprintf('%+d microseconds', (int) round($delay * 1_000_000))),
        };

        return $this->executor->createTimerAt($fireAt);
    }

    /**
     * Wait for every task. Yield the result to get an array with the input's keys, in the input's
     * order, mapped to each task's result.
     *
     * It fails fast: when a task fails, the earliest failure in history order, not in array order,
     * is rethrown unchanged (TaskFailedException, or ExternalEventTimeoutException for a timed
     * event wait). Tasks that are still pending are left alone. `whenAll([])` resolves to `[]`
     * without waiting. The tasks may be of any kind, including other composites.
     *
     * @param array<array-key, Task> $tasks
     * @throws \InvalidArgumentException When an element is not a Task or the same Task appears twice
     */
    public function whenAll(array $tasks): Task
    {
        return new WhenAllTask($tasks);
    }

    /**
     * Wait for the first task to resolve. Yield the result to get that Task object, so callers
     * can compare it with `===` and read its outcome with `getResult()`. A failed winner is not
     * thrown: `getResult()` throws it. The other tasks stay pending, and yielding one later
     * continues it.
     *
     * @param array<array-key, Task> $tasks
     * @throws \InvalidArgumentException When the array is empty, an element is not a Task, or the same Task appears twice
     */
    public function whenAny(array $tasks): Task
    {
        return new WhenAnyTask($tasks);
    }

    /**
     * Wait for an external event.
     *
     * @param string $eventName Event name to wait for
     * @param int|null $timeoutSeconds Optional timeout in seconds. A timeout throws
     *                                  ExternalEventTimeoutException into the orchestrator.
     * @return EventWaitTask Yield it to get the event data
     * @throws ExternalEventTimeoutException When the timeout expires before the event is raised.
     * @throws \InvalidArgumentException When the timeout is negative.
     */
    public function waitForExternalEvent(string $eventName, ?int $timeoutSeconds = null): Task
    {
        return $this->executor->waitForEvent($eventName, $timeoutSeconds);
    }

    /**
     * Set the custom status for the workflow.
     */
    public function setCustomStatus(mixed $status): void
    {
        $this->executor->setCustomStatus($status);
    }

    /**
     * Get the custom status for the workflow.
     */
    public function getCustomStatus(): mixed
    {
        return $this->executor->getCustomStatus();
    }

    /**
     * Continue the workflow as a new instance (fan-out pattern).
     *
     * @param mixed $newInput Input for the new workflow instance
     */
    public function continueAsNew(mixed $newInput): never
    {
        throw new ContinueAsNewException($newInput);
    }
}
