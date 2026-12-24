<?php

declare(strict_types=1);

namespace Dapr\Workflow;

use Dapr\Helpers\Internal\Hydrator;
use Dapr\Workflow\Internal\Replay\OrchestrationExecutor;
use Dapr\Workflow\Internal\Replay\Replay;
use Dapr\Workflow\Internal\Replay\TimerRange;
use Dapr\Workflow\Internal\Task\WhenAllTask;
use Dapr\Workflow\Internal\Task\WhenAnyTask;
use Dapr\Workflow\Internal\Worker\JsonPayload;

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
 * - Sequence IDs are allocated only by `callActivity()`, `callChildWorkflow()`, `scheduleNewWorkflow()`, `createTimer()`,
 *   timed `waitForExternalEvent()` calls, completions, and retry-chain transitions (each retry
 *   allocates one ID for its timer and one for the next attempt). `whenAll()` and `whenAny()`
 *   allocate none.
 * - When a workflow waits for a task, the executor resolves every task in its tree in ascending
 *   history position, never by array position, unordered iteration, wall-clock time, or randomness.
 *   Events are claimed in depth-first child order.
 * - All time inputs come from history. Whether an external event had already arrived when a timed
 *   wait began is determined solely by history order (comparing the event against the wait's
 *   sequence ID), so replays allocate identical IDs.
 * - History is append-only: IDs allocated in earlier turns remain identical on every replay.
 * - Predicates and orchestrator code must be pure functions of their inputs and history-derived
 *   values.
 */
// @mago-expect lint:too-many-methods — workflow authoring APIs are exposed through this context
final class WorkflowContext
{
    /**
     * @internal created by the worker
     */
    public function __construct(
        private readonly string $instanceId,
        private readonly OrchestrationExecutor $executor,
    ) {}

    /** Read on every call, because the executor replaces it while it closes a function that waits. */
    private Replay $replay {
        get => $this->executor->replay;
    }

    /**
     * Get the workflow instance ID.
     */
    public function getInstanceId(): string
    {
        return $this->instanceId;
    }

    /**
     * What the workflow that called this one has recorded, if it shared that with `propagateHistory`. It stays the same
     * on every replay, so the workflow may decide by it.
     *
     * After {@see continueAsNew()} the last entry is the previous run of this workflow itself. The caller is then
     * still in the list only if it shared {@see HistoryPropagation::Lineage}.
     *
     * @return list<PropagatedHistory> the most recent workflow last
     */
    public function getPropagatedHistory(): array
    {
        return $this->executor->propagatedHistory();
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
        return $this->replay->clock->now();
    }

    /**
     * Returns another ID on every call, also after {@see continueAsNew()}, and the same IDs when the workflow is replayed.
     *
     * Use this instead of uniqid(), random_int(), or rand() in orchestrators. It is unique, but not a secret: whoever
     * knows the history of the instance can compute it.
     *
     * @param string $purpose A label to differentiate random IDs (e.g., 'correlation')
     */
    public function getRandomId(string $purpose = ''): string
    {
        return $this->replay->randomId($purpose);
    }

    /**
     * Check if the orchestrator is currently replaying past events.
     *
     * During replay, all completed tasks are resolved inline and the function
     * goes on. This flag is true while processing history events.
     */
    public function isReplaying(): bool
    {
        return $this->replay->clock->isReplaying;
    }

    /**
     * Whether this instance runs the changed code that you guard with the patch.
     *
     * Use it to change a workflow while instances are running:
     *
     *     if ($context->isPatched('fraud-check')) {
     *         $context->callActivity('CheckFraud', $order)->await();
     *     }
     *
     * An instance takes the patch if it gets here for the first time with the new code, and then keeps it. An instance
     * that had passed this point before stays on the old path. The answer for a patch stays the same until the instance
     * continues as new, so use a new name for every change. Remove the guard once no instance without the patch is left.
     *
     * @throws \LogicException in a workflow with {@see Registry::versionedWorkflow() named versions}
     */
    public function isPatched(string $patch): bool
    {
        return $this->replay->isPatched($patch);
    }

    /**
     * Call an activity by name and return its result.
     *
     * {@see Task::await()} of the returned task waits for the result. A failed activity throws TaskFailedException into the orchestrator.
     *
     * With a retry policy, a failed attempt is retried on a durable timer until an attempt succeeds
     * or the policy gives up, and the task then fails with the last attempt's TaskFailedException.
     * Every attempt shares one task execution ID (ActivityContext::getTaskExecutionId()). A
     * retrying task that is never awaited makes no further attempts.
     *
     * @template T of object
     *
     * @param string $name Activity name
     * @param mixed  $input Input to pass to the activity
     * @param ?RetryPolicy $retryPolicy Optional retry policy
     * @param ?string $appId App that runs the activity, if it is not this one
     * @param ?HistoryPropagation $propagateHistory shares the history of this workflow, which the activity reads with
     *        {@see ActivityContext::getPropagatedHistory()}
     * @param class-string<T>|'mixed'|'array'|'string'|'int'|'float'|'bool' $as type of the result. A `null` result stays `null`. Any
     *        other that does not fit throws an `InvalidArgumentException` into the orchestrator.
     *
     * @return Task<($as is 'mixed' ? mixed : ($as is 'array' ? array<array-key, mixed>|null : ($as is 'string' ? string|null : ($as is 'int' ? int|null : ($as is 'float' ? float|null : ($as is 'bool' ? bool|null : T|null))))))>
     *
     * @throws \InvalidArgumentException When the app ID is empty or the type unknown
     */
    // @mago-expect lint:excessive-parameter-list — all arguments after the name are optional and named
    public function callActivity(
        string $name,
        mixed $input = null,
        ?RetryPolicy $retryPolicy = null,
        ?string $appId = null,
        string $as = 'mixed',
        ?HistoryPropagation $propagateHistory = null,
    ): Task {
        self::assertType($as);

        return $this->replay->scheduleActivity(
            $name,
            $input,
            $retryPolicy,
            self::checked('app', $appId),
            $propagateHistory,
        )->as($as)->in($this->executor->fiber);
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
     * back to the first attempt's instance ID. A child workflow that is never awaited is not retried.
     *
     * @template T of object
     *
     * @param ?RetryPolicy $retryPolicy Optional retry policy
     * @param ?string $appId App that runs the child workflow, if it is not this one
     * @param ?HistoryPropagation $propagateHistory shares the history of this workflow, which the child workflow reads with
     *        {@see self::getPropagatedHistory()}
     * @param class-string<T>|'mixed'|'array'|'string'|'int'|'float'|'bool' $as type of the result. A `null` result stays `null`. Any
     *        other that does not fit throws an `InvalidArgumentException` into the orchestrator.
     *
     * @return Task<($as is 'mixed' ? mixed : ($as is 'array' ? array<array-key, mixed>|null : ($as is 'string' ? string|null : ($as is 'int' ? int|null : ($as is 'float' ? float|null : ($as is 'bool' ? bool|null : T|null))))))>
     *
     * @throws \InvalidArgumentException When the app ID is empty or the type unknown
     */
    // @mago-expect lint:excessive-parameter-list — all arguments after the name are optional and named
    public function callChildWorkflow(
        string $name,
        mixed $input = null,
        ?string $instanceId = null,
        ?RetryPolicy $retryPolicy = null,
        ?string $appId = null,
        string $as = 'mixed',
        ?HistoryPropagation $propagateHistory = null,
    ): Task {
        self::assertType($as);

        return $this->replay->scheduleChildWorkflow(
            $name,
            $input,
            $instanceId,
            $retryPolicy,
            self::checked('app', $appId),
            $propagateHistory,
        )->as($as)->in($this->executor->fiber);
    }

    /**
     * Start another workflow without waiting for it, and return its instance ID.
     *
     * Unlike a child workflow, it is independent: its result or failure does not come back, and terminating this
     * workflow does not end it. There is nothing to wait for.
     *
     * Dapr may repeat a turn, so the workflow can start twice. If that matters, pass an `$instanceId` that is unique to the
     * purpose, and make the workflow idempotent. Dapr drops the start of an instance that is running already, and restarts
     * one that has finished.
     *
     * @param ?string $instanceId Instance ID; generated when omitted
     * @param ?\DateTimeInterface $startAt Earliest start. Derive it from {@see getCurrentDateTime()}.
     * @param ?string $appId App that runs the workflow, if it is not this one
     *
     * @throws \InvalidArgumentException When an ID is empty or the start time is out of range
     */
    public function scheduleNewWorkflow(
        string $name,
        mixed $input = null,
        ?string $instanceId = null,
        ?\DateTimeInterface $startAt = null,
        ?string $appId = null,
    ): string {
        return $this->replay->startWorkflow(
            $name,
            $input,
            self::checked('instance', $instanceId),
            $startAt === null ? null : \DateTimeImmutable::createFromInterface($startAt),
            self::checked('app', $appId),
        );
    }

    /**
     * Create a timer. `await()` waits until it fires.
     *
     * @param int|float|\DateInterval|\DateTimeInterface $delay Delay in seconds (fractions allowed) or interval,
     *                                                       measured from {@see getCurrentDateTime()}, or an explicit
     *                                                       fire time. Never derive it from the wall clock: replays
     *                                                       must compute the same value.
     *
     * @return Task<null>
     */
    public function createTimer(int|float|\DateInterval|\DateTimeInterface $delay): Task
    {
        $now = $this->replay->clock->now();
        $fireAt = match (true) {
            $delay instanceof \DateTimeInterface => \DateTimeImmutable::createFromInterface($delay),
            $delay instanceof \DateInterval => $now->add($delay),
            default => TimerRange::after($now, $delay),
        };

        return $this->replay->createTimer($fireAt)->in($this->executor->fiber);
    }

    /**
     * Wait for every task. `await()` returns an array mapping the input keys, in input order,
     * to each task's result.
     *
     * Fails fast: when any task fails, the earliest failure in history order (not array order) is
     * rethrown unchanged (`TaskFailedException`, or `ExternalEventTimeoutException` for a timed
     * event wait). Still-pending tasks are left alone. `whenAll([])` resolves immediately to `[]`.
     * Tasks may be of any kind, including nested composites.
     *
     * @template K of array-key
     * @template V
     *
     * @param array<K, Task<V>> $tasks
     *
     * @return Task<($tasks is list ? list<V> : array<K, V>)>
     *
     * @throws \InvalidArgumentException When an element is not a Task or the same Task appears twice
     */
    public function whenAll(array $tasks): Task
    {
        return new WhenAllTask($tasks)->in($this->executor->fiber);
    }

    /**
     * Wait for the first task to settle. `await()` returns the winning `Task` instance, which
     * callers can compare with `===` and inspect via `getResult()`. A failed winner is not thrown
     * here; `getResult()` rethrows it. The remaining tasks stay pending and can be awaited later.
     *
     * @template V
     *
     * @param array<array-key, Task<V>> $tasks at least one
     *
     * @return Task<Task<V>>
     *
     * @throws \InvalidArgumentException When the array is empty, an element is not a Task, or the same Task appears twice
     */
    public function whenAny(array $tasks): Task
    {
        return new WhenAnyTask($tasks)->in($this->executor->fiber);
    }

    /**
     * Wait for an external event.
     *
     * @template T of object
     *
     * @param string $eventName Event name to wait for
     * @param int|null $timeoutSeconds Optional timeout in seconds. A timeout throws
     *                                  ExternalEventTimeoutException into the orchestrator.
     * @param class-string<T>|'mixed'|'array'|'string'|'int'|'float'|'bool' $as type of the event data. `null` stays `null`. Any
     *        other that does not fit throws an `InvalidArgumentException` into the orchestrator.
     *
     * @return Task<($as is 'mixed' ? mixed : ($as is 'array' ? array<array-key, mixed>|null : ($as is 'string' ? string|null : ($as is 'int' ? int|null : ($as is 'float' ? float|null : ($as is 'bool' ? bool|null : T|null))))))>
     *
     * @throws ExternalEventTimeoutException When the timeout expires before the event is raised.
     * @throws \InvalidArgumentException When the timeout is negative or the type unknown.
     */
    public function waitForExternalEvent(string $eventName, ?int $timeoutSeconds = null, string $as = 'mixed'): Task
    {
        self::assertType($as);

        return $this->replay->events->waitForEvent($eventName, $timeoutSeconds)->as($as)->in($this->executor->fiber);
    }

    /**
     * Set the custom status for the workflow. It stays when the workflow fails.
     *
     * @throws \JsonException When the status cannot be encoded as JSON
     */
    public function setCustomStatus(mixed $status): void
    {
        $snapshot = JsonPayload::snapshot($status);
        JsonPayload::encode($snapshot); // fails here, not when the turn is answered

        $this->replay->customStatus = $snapshot;
    }

    /**
     * Ends this run and starts the workflow again with a new input and an empty history, under the same instance ID.
     * Events that were not consumed are kept. Use it for workflows that run without an end.
     */
    public function continueAsNew(mixed $newInput): never
    {
        $this->replay->continueAsNew($newInput);
    }

    /**
     * @throws \InvalidArgumentException when the ID is empty
     */
    private static function checked(string $kind, ?string $id): ?string
    {
        return $id === '' ? throw new \InvalidArgumentException("The {$kind} ID must not be empty.") : $id;
    }

    /**
     * Checked before anything is scheduled, so that a call that throws leaves nothing behind.
     *
     * @throws \InvalidArgumentException when there is no such type
     */
    private static function assertType(string $as): void
    {
        Hydrator::hydrate($as, null);
    }
}
