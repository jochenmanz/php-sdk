<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Replay;

use Dapr\Workflow\FailureDetails;
use Dapr\Workflow\Internal\History\Completed;
use Dapr\Workflow\Internal\History\EventRaised;
use Dapr\Workflow\Internal\History\ExecutionResumed;
use Dapr\Workflow\Internal\History\ExecutionStarted;
use Dapr\Workflow\Internal\History\ExecutionSuspended;
use Dapr\Workflow\Internal\History\ExecutionTerminated;
use Dapr\Workflow\Internal\History\Failed;
use Dapr\Workflow\Internal\History\HistoryEvent;
use Dapr\Workflow\Internal\History\HistoryEventData;
use Dapr\Workflow\Internal\History\TaskEvent;
use Dapr\Workflow\Internal\History\WorkflowStarted;
use Dapr\Workflow\Internal\Task\TaskResolution;
use DateTimeImmutable;

/**
 * What the history of a workflow instance says. {@see apply()} folds the events in order; from then on it is only read.
 *
 * History comes from the sidecar, so lifecycle events that do not fit the phase (a suspend after termination, a resume
 * without a suspend) are ignored.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect — one small branch per kind of event
// @mago-expect lint:too-many-properties — one per question that a replay asks
final class RecordedHistory
{
    /** @var array<int, array{event: TaskEvent, order: int}> by sequence ID */
    public private(set) array $scheduled = [];

    /** @var array<int, array{value: mixed, at: TaskResolution}> by sequence ID */
    public private(set) array $results = [];

    /** @var array<int, array{failure: FailureDetails, at: TaskResolution}> by sequence ID */
    public private(set) array $failures = [];

    /** @var array<string, list<array{value: mixed, at: TaskResolution, event: HistoryEvent}>> by {@see EventRaised::key()} */
    public private(set) array $raisedEvents = [];

    /** @var list<string> patches taken in earlier turns, in the order the workflow reached them */
    public private(set) array $patches = [];

    public private(set) OrchestrationPhase $phase = OrchestrationPhase::Active;

    public private(set) mixed $terminationOutput = null;

    public bool $isSuspended {
        get => $this->phase === OrchestrationPhase::Suspended;
    }

    public bool $isTerminated {
        get => $this->phase === OrchestrationPhase::Terminated;
    }

    /** @var list<HistoryEvent> events received while suspended, applied on resume */
    private array $suspendedEvents = [];

    private ?DateTimeImmutable $turnTime = null;

    private int $nextOrder = 0;

    /**
     * @param list<HistoryEvent> $pastEvents
     * @param list<HistoryEvent> $newEvents
     */
    public static function of(array $pastEvents, array $newEvents): self
    {
        $history = new self();
        foreach ($pastEvents as $event) {
            $history->apply($event, replay: true);
        }
        foreach ($newEvents as $event) {
            $history->apply($event, replay: false);
        }

        return $history;
    }

    /**
     * Whether the workflow has run in an earlier turn. Dapr may store other events first, for example that the first turn
     * was stalled.
     *
     * @param list<HistoryEvent> $pastEvents
     */
    public static function hasStarted(array $pastEvents): bool
    {
        return array_any($pastEvents, static fn(HistoryEvent $event): bool => $event->data instanceof ExecutionStarted);
    }

    /**
     * The orchestration's start time: the scheduled start of the first execution that has one, otherwise the
     * timestamp of the first turn.
     *
     * @param list<HistoryEvent> $events
     */
    public static function startTime(array $events): ?DateTimeImmutable
    {
        foreach ($events as $event) {
            if ($event->data instanceof ExecutionStarted && $event->data->scheduledTime !== null) {
                return $event->data->scheduledTime;
            }
        }
        foreach ($events as $event) {
            if ($event->data instanceof WorkflowStarted && $event->timestamp !== null) {
                return $event->timestamp;
            }
        }

        return null;
    }

    /**
     * What tells this continue-as-new generation of an instance from the others: the time at which it was started.
     *
     * The execution ID cannot do this. After continue-as-new, Dapr runs the first turn with another execution ID than the
     * turns that replay it.
     *
     * @param list<HistoryEvent> $events
     */
    public static function generation(array $events): ?string
    {
        return array_find(
            $events,
            static fn(HistoryEvent $event): bool => $event->data instanceof ExecutionStarted,
        )?->timestamp?->format('U.u');
    }

    public function apply(HistoryEvent $event, bool $replay): void
    {
        $data = $event->data;

        if ($data instanceof WorkflowStarted) {
            $this->patches = [...$this->patches, ...$data->patches];
            if ($event->timestamp !== null) {
                $this->turnTime = $event->timestamp;
                return;
            }
        }

        if ($this->isSuspended && !self::changesPhase($data)) {
            // Arrival order is not history order: the event takes its place when the orchestration resumes.
            $this->suspendedEvents[] = $event;
            return;
        }

        $at = new TaskResolution(
            time: $this->turnTime ?? $event->timestamp,
            replay: $replay,
            order: $this->nextOrder++,
        );

        match (true) {
            $data instanceof TaskEvent => $this->scheduled[$data->taskId] = ['event' => $data, 'order' => $at->order],
            $data instanceof Completed => $this->results[$data->taskId] = ['value' => $data->result, 'at' => $at],
            $data instanceof Failed => $this->failures[$data->taskId] = ['failure' => $data->failure, 'at' => $at],
            $data instanceof EventRaised => $this->raisedEvents[EventRaised::key($data->name)][] = [
                'value' => $data->data,
                'at' => $at,
                'event' => $event,
            ],
            $data instanceof ExecutionSuspended => $this->suspend(),
            $data instanceof ExecutionResumed => $this->resume($replay),
            $data instanceof ExecutionTerminated => $this->terminate($data->output),
            default => null, // `Unrecognized`, and a `WorkflowStarted` without a timestamp: only their place in the order counts
        };
    }

    /**
     * Whether the event counts at once, even while the orchestration is suspended. A second suspend does, and changes
     * nothing then: for Dapr, one resume ends any number of them.
     */
    private static function changesPhase(HistoryEventData $data): bool
    {
        return (
            $data instanceof ExecutionSuspended
            || $data instanceof ExecutionResumed
            || $data instanceof ExecutionTerminated
        );
    }

    private function suspend(): void
    {
        if ($this->phase === OrchestrationPhase::Active) {
            $this->phase = OrchestrationPhase::Suspended;
        }
    }

    private function terminate(mixed $output): void
    {
        $this->phase = OrchestrationPhase::Terminated;
        $this->terminationOutput = $output;
        // The orchestration is finished; discard events that arrived while it was suspended.
        $this->suspendedEvents = [];
    }

    /**
     * @param bool $replay whether an earlier turn has resumed already. The workflow has not seen the buffered events
     *                     otherwise, even if they arrived in an earlier turn.
     */
    private function resume(bool $replay): void
    {
        if ($this->phase !== OrchestrationPhase::Suspended) {
            return;
        }

        $this->phase = OrchestrationPhase::Active;
        $buffered = $this->suspendedEvents;
        $this->suspendedEvents = [];
        foreach ($buffered as $event) {
            $this->apply($event, $replay);
        }
    }
}
