<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Replay;

use Dapr\Workflow\ContinueAsNewException;
use Dapr\Workflow\HistoryPropagation;
use Dapr\Workflow\Internal\Action\ContinueAsNew;
use Dapr\Workflow\Internal\Action\CreateChildWorkflow;
use Dapr\Workflow\Internal\Action\CreateTimer;
use Dapr\Workflow\Internal\Action\OrchestrationAction;
use Dapr\Workflow\Internal\Action\PostponeContinueAsNew;
use Dapr\Workflow\Internal\Action\ScheduleTask;
use Dapr\Workflow\Internal\Action\StartIndependentWorkflow;
use Dapr\Workflow\Internal\Task\ResolvableTask;
use Dapr\Workflow\Internal\Task\RetryingTask;
use Dapr\Workflow\Internal\Worker\WorkflowVersion;
use Dapr\Workflow\NonDeterministicWorkflowException;
use Dapr\Workflow\RetryPolicy;
use Dapr\Workflow\TaskKind;

/**
 * One run of the workflow function: what the function asks for through its {@see \Dapr\Workflow\WorkflowContext}, matched
 * with what history knows about it.
 *
 * @internal
 */
final class Replay
{
    public readonly TaskSchedule $schedule;

    public readonly TaskIds $ids;

    public readonly EventWaits $events;

    public readonly TaskResolver $resolver;

    public mixed $customStatus = null;

    /** The workflow's request to restart; the first one stands, even if the workflow swallows the exception. */
    public private(set) ?ContinueAsNew $continuation = null;

    /** @var array<string, bool> whether the workflow takes each patch it has asked for */
    private array $patches = [];

    private int $randomIds = 0;

    /**
     * @param ?string $version the named version that the workflow function implements
     */
    public function __construct(
        private readonly string $instanceId,
        string $executionId,
        private readonly ?string $version = null,
        public readonly RecordedHistory $history = new RecordedHistory(),
        public readonly ReplayClock $clock = new ReplayClock(),
    ) {
        $this->schedule = new TaskSchedule($history);
        $this->ids = new TaskIds($history, $instanceId, $executionId);
        $this->events = new EventWaits($history, $clock, $this->schedule);
        $retries = new RetryChains($history, $clock, $this->schedule, $this->ids);
        $this->resolver = new TaskResolver($history, $clock, $retries, $this->events);
    }

    /**
     * Schedule an activity. With a retry policy the returned task runs the whole retry chain: only the first attempt is
     * scheduled here, and {@see RetryChains} adds the retry timers and later attempts as it reaches the failures in
     * history.
     */
    public function scheduleActivity(
        string $name,
        mixed $input,
        ?RetryPolicy $retryPolicy,
        ?string $appId,
        ?HistoryPropagation $propagation = null,
    ): ResolvableTask {
        $taskId = $this->schedule->allocate(
            TaskKind::Activity,
            $name,
            fn(int $id): OrchestrationAction => new ScheduleTask(
                $name,
                $input,
                $this->ids->taskExecutionId($id),
                $appId,
                $propagation,
            ),
        );

        return $retryPolicy === null
            ? new ResolvableTask($taskId, TaskKind::Activity, $name)
            : new RetryingTask(
                $taskId,
                TaskKind::Activity,
                $name,
                $input,
                $retryPolicy,
                $this->clock->now(),
                appId: $appId,
                propagation: $propagation,
            );
    }

    /**
     * Schedule a child workflow. With a retry policy the returned task runs the whole retry chain,
     * as for activities. Every attempt is a new child instance with an ID derived from the attempt's
     * own sequence ID, unless an explicit instance ID is given: that ID is then reused by every
     * attempt, as durabletask-go does.
     */
    // @mago-expect lint:excessive-parameter-list — the arguments of WorkflowContext::callChildWorkflow()
    public function scheduleChildWorkflow(
        string $name,
        mixed $input,
        ?string $instanceId,
        ?RetryPolicy $retryPolicy,
        ?string $appId,
        ?HistoryPropagation $propagation = null,
    ): ResolvableTask {
        $taskId = $this->schedule->allocate(
            TaskKind::ChildWorkflow,
            $name,
            fn(int $id): OrchestrationAction => new CreateChildWorkflow(
                $this->ids->childWorkflow($id, $instanceId),
                $name,
                $input,
                appId: $appId,
                propagation: $propagation,
            ),
        );

        return $retryPolicy === null
            ? new ResolvableTask($taskId, TaskKind::ChildWorkflow, $name)
            : new RetryingTask(
                $taskId,
                TaskKind::ChildWorkflow,
                $name,
                $input,
                $retryPolicy,
                $this->clock->now(),
                $instanceId,
                $appId,
                $propagation,
            );
    }

    /**
     * Start a workflow that does not report back, and return its instance ID.
     */
    public function startWorkflow(
        string $name,
        mixed $input,
        ?string $instanceId,
        ?\DateTimeImmutable $startAt,
        ?string $appId,
    ): string {
        if ($startAt !== null) {
            TimerRange::assertContains($startAt);
        }
        $taskId = $this->schedule->allocate(
            TaskKind::IndependentWorkflow,
            $name,
            fn(int $id): OrchestrationAction => new StartIndependentWorkflow(
                $this->ids->independentWorkflow($id, $instanceId),
                $name,
                $input,
                $startAt,
                $appId,
            ),
        );

        return $this->ids->independentWorkflow($taskId, $instanceId);
    }

    /**
     * A timer that fires at `$fireAt`; a time in the past fires on the next turn.
     */
    public function createTimer(\DateTimeImmutable $fireAt): ResolvableTask
    {
        TimerRange::assertContains($fireAt);
        $taskId = $this->schedule->allocate(
            TaskKind::Timer,
            'createTimer',
            static fn(): OrchestrationAction => new CreateTimer($fireAt),
        );

        return new ResolvableTask($taskId, TaskKind::Timer, 'timer');
    }

    /**
     * A patch is taken where the workflow gets for the first time. A replay takes it only when history recorded it: the
     * code that ran back then did not have the patch otherwise.
     */
    public function isPatched(string $patch): bool
    {
        if ($this->version !== null) {
            throw new \LogicException(
                'isPatched() does not work in a workflow with named versions, because Dapr forgets the version of an '
                . 'instance once it records a patch. Add another version instead.',
            );
        }

        return $this->patches[$patch] ??= !$this->clock->isReplaying || in_array($patch, $this->history->patches, true);
    }

    /**
     * The code that this run has used. A terminated workflow does not run, so its history answers.
     */
    public function version(): WorkflowVersion
    {
        return new WorkflowVersion(
            $this->version,
            $this->history->isTerminated
                ? $this->history->patches
                : array_map(strval(...), array_keys($this->patches, true, true)),
        );
    }

    /**
     * Version 2 uses a distinct call ordinal. Version 1 uses the next task position, which repeats until a task is
     * scheduled.
     */
    public function randomId(string $purpose, int $version): string
    {
        $position = match ($version) {
            1 => $this->schedule->nextTaskId,
            2 => $this->randomIds++,
            default => throw new \InvalidArgumentException("Unsupported random ID version: {$version}"),
        };

        return hash('sha256', $this->instanceId . '-' . $purpose . '-' . $position);
    }

    public function continueAsNew(mixed $newInput): never
    {
        $this->continuation ??= new ContinueAsNew($newInput);

        throw new ContinueAsNewException($newInput);
    }

    /**
     * @throws NonDeterministicWorkflowException when history holds tasks that this run did not reach before it ended
     */
    public function assertNothingLeftInHistory(): void
    {
        foreach ($this->history->scheduled as $id => ['event' => $recorded]) {
            $name = $recorded->recordedName();
            $isPostponed = $this->continuation !== null && $name === PostponeContinueAsNew::NAME;
            if ($id >= $this->schedule->nextTaskId && !$isPostponed) {
                throw new NonDeterministicWorkflowException(
                    $id,
                    $recorded->kind()->value,
                    $name,
                    'workflow exit',
                    null,
                );
            }
        }
    }
}
