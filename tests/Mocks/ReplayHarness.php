<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks;

use Dapr\Workflow\Internal\Action\CompleteOrchestration;
use Dapr\Workflow\Internal\Action\CreateActivityRetryTimer;
use Dapr\Workflow\Internal\Action\CreateChildWorkflow;
use Dapr\Workflow\Internal\Action\CreateChildWorkflowRetryTimer;
use Dapr\Workflow\Internal\Action\CreateEventTimeout;
use Dapr\Workflow\Internal\Action\CreateTimer;
use Dapr\Workflow\Internal\Action\OrchestrationAction;
use Dapr\Workflow\Internal\Action\PostponeContinueAsNew;
use Dapr\Workflow\Internal\Action\ScheduleTask;
use Dapr\Workflow\Internal\Action\StartIndependentWorkflow;
use Dapr\Workflow\Internal\Replay\OrchestrationExecutor;
use Dapr\Workflow\Internal\Replay\OrchestrationResult;
use Dapr\Workflow\WorkflowContext;
use PHPUnit\Framework\Assert;

/**
 * Drives OrchestrationExecutor turn by turn the way the sidecar does, and proves that
 * replaying the history it accumulates is deterministic.
 *
 * Each turn() hands the executor the history so far plus a `workflowStarted` timestamp and the
 * scripted events, then records the scheduled events the sidecar would add for the emitted actions.
 * The orchestrator receives an \ArrayObject as its third argument to record what it sees
 * (results, caught exceptions, clock readings); the harness compares those observations across
 * replays. Do not record isReplaying(): it legitimately differs between replays.
 *
 * Replay assertions (assertReplayStable), for every turn k:
 * - History prefix: the history after turn k, including the scheduled events recorded for its
 *   actions, executed with no new events, emits nothing but the turn's terminal action and
 *   produces the turn's observations.
 * - Input prefix: the same history without turn k's scheduled events (and without any later
 *   turn) executed with no new events re-emits exactly the turn's actions (IDs, kinds,
 *   payloads, fireAt).
 */
final class ReplayHarness
{
    /** @var callable(WorkflowContext, mixed, \ArrayObject): mixed */
    private $orchestrator;

    private \DateTimeImmutable $startTime;

    /** @var list<array<string, mixed>> */
    private array $history = [];

    /**
     * `inputEnd` is the length of the input prefix (history after the turn's incoming events);
     * `historyEnd` is the length of the history prefix (the input prefix plus the scheduled
     * events recorded for the turn's actions).
     *
     * @var list<array{
     *     actions: array<int, OrchestrationAction>,
     *     observed: list<mixed>,
     *     inputEnd: int,
     *     historyEnd: int,
     * }>
     */
    private array $turns = [];

    /**
     * @param callable(WorkflowContext, mixed, \ArrayObject): mixed $orchestrator
     */
    public function __construct(
        callable $orchestrator,
        private readonly mixed $input = null,
        private readonly string $instanceId = 'replay-1',
        string $startTime = '2026-01-01T00:00:00+00:00',
        private readonly string $executionId = 'execution-1',
    ) {
        $this->orchestrator = $orchestrator;
        $this->startTime = new \DateTimeImmutable($startTime);
    }

    /**
     * Run one executor turn. The first call also delivers `executionStarted`.
     *
     * @param list<array<string, mixed>> $events Scripted events from the sidecar, e.g. self::completed()
     * @param ?string                    $at     Turn timestamp; defaults to one minute per turn after the start
     */
    public function turn(array $events = [], ?string $at = null): OrchestrationResult
    {
        $turnNumber = count($this->turns);
        $timestamp = $at !== null
            ? new \DateTimeImmutable($at)
            : $this->startTime->modify('+' . $turnNumber . ' minutes');

        $newEvents = [['type' => 'workflowStarted', 'timestamp' => $timestamp]];
        if ($turnNumber === 0) {
            $newEvents[] = ['type' => 'executionStarted', 'name' => 'Harness', 'input' => $this->input];
        }
        array_push($newEvents, ...$events);

        [$result, $observed] = $this->execute($this->history, $newEvents);

        array_push($this->history, ...$newEvents);
        $inputEnd = count($this->history);
        foreach ($result->actions as $taskId => $action) {
            $scheduled = self::scheduledEvent($taskId, $action);
            if ($scheduled !== null) {
                $this->history[] = $scheduled;
            }
        }

        $this->turns[] = [
            'actions' => $result->actions,
            'observed' => $observed,
            'inputEnd' => $inputEnd,
            'historyEnd' => count($this->history),
        ];

        return $result;
    }

    /**
     * What the orchestrator recorded during the given turn (0-based; default: the latest).
     *
     * @return list<mixed>
     */
    public function observed(?int $turn = null): array
    {
        return $this->turns[$turn ?? array_key_last($this->turns)]['observed'];
    }

    /**
     * The history the sidecar would hold now.
     *
     * @return list<array<string, mixed>>
     */
    public function history(): array
    {
        return $this->history;
    }

    /**
     * Assert the replay-determinism contract over every turn run so far.
     */
    public function assertReplayStable(): void
    {
        Assert::assertNotSame([], $this->turns, 'Run at least one turn before asserting replay stability.');

        foreach ($this->turns as $number => $turn) {
            [$replayed, $observed] = $this->execute(array_slice($this->history, 0, $turn['historyEnd']), []);

            Assert::assertEquals(
                self::terminalActions($turn['actions']),
                $replayed->actions,
                "Turn {$number}: replaying the history prefix must emit nothing but its terminal action.",
            );
            Assert::assertEquals(
                $turn['observed'],
                $observed,
                "Turn {$number}: replaying the history prefix changed what the orchestrator observed.",
            );

            // The input prefix lacks the events the sidecar recorded for this turn's actions, so
            // the orchestrator must emit those actions again.
            [$rebuilt] = $this->execute(array_slice($this->history, 0, $turn['inputEnd']), []);

            Assert::assertEquals(
                $turn['actions'],
                $rebuilt->actions,
                "Turn {$number}: replaying the input prefix did not reproduce the turn's actions.",
            );
        }
    }

    /** @return array<string, mixed> */
    public static function completed(int $taskId, mixed $result = null): array
    {
        return ['type' => 'taskCompleted', 'taskId' => $taskId, 'result' => $result];
    }

    /**
     * @param array<string, mixed> $details Extra failureDetails keys, e.g. ['isNonRetriable' => true]
     * @return array<string, mixed>
     */
    public static function failed(
        int $taskId,
        string $errorType = 'Error',
        string $errorMessage = 'failed',
        array $details = [],
    ): array {
        return [
            'type' => 'taskFailed',
            'taskId' => $taskId,
            'failureDetails' => [...$details, 'errorType' => $errorType, 'errorMessage' => $errorMessage],
        ];
    }

    /** @return array<string, mixed> */
    public static function childCompleted(int $taskId, mixed $result = null): array
    {
        return ['type' => 'childWorkflowInstanceCompleted', 'taskId' => $taskId, 'result' => $result];
    }

    /**
     * @param array<string, mixed> $details Extra failureDetails keys, e.g. ['isNonRetriable' => true]
     * @return array<string, mixed>
     */
    public static function childFailed(
        int $taskId,
        string $errorType = 'Error',
        string $errorMessage = 'failed',
        array $details = [],
    ): array {
        return [
            'type' => 'childWorkflowInstanceFailed',
            'taskId' => $taskId,
            'failureDetails' => [...$details, 'errorType' => $errorType, 'errorMessage' => $errorMessage],
        ];
    }

    /** @return array<string, mixed> */
    public static function timerFired(int $taskId): array
    {
        return ['type' => 'timerFired', 'taskId' => $taskId];
    }

    /** @return array<string, mixed> */
    public static function eventRaised(string $name, mixed $data = null): array
    {
        return ['type' => 'eventRaised', 'eventName' => $name, 'data' => $data];
    }

    /** @return array<string, mixed> */
    public static function suspended(): array
    {
        return ['type' => 'executionSuspended'];
    }

    /** @return array<string, mixed> */
    public static function resumed(): array
    {
        return ['type' => 'executionResumed'];
    }

    /**
     * Run a fresh executor, as the worker does for every work item.
     *
     * @param list<array<string, mixed>> $pastEvents
     * @param list<array<string, mixed>> $newEvents
     * @return array{0: OrchestrationResult, 1: list<mixed>}
     */
    private function execute(array $pastEvents, array $newEvents): array
    {
        $observed = new \ArrayObject();
        $orchestrator = $this->orchestrator;

        $result = new \Dapr\Tests\Mocks\ArrayHistoryExecutor($this->instanceId, $this->executionId)->execute(
            static fn(WorkflowContext $ctx, mixed $input): mixed => $orchestrator($ctx, $input, $observed),
            $this->input,
            $pastEvents,
            $newEvents,
        );

        return [$result, $observed->getArrayCopy()];
    }

    /**
     * The class of every action, in order, for asserting which kinds of action a turn emitted.
     *
     * @param array<int, OrchestrationAction> $actions
     * @return list<class-string<OrchestrationAction>>
     */
    public static function actionClasses(array $actions): array
    {
        return array_values(array_map(static fn(OrchestrationAction $action): string => $action::class, $actions));
    }

    /**
     * The history event the sidecar records for an emitted action, if it records one.
     *
     * @return ?array<string, mixed>
     */
    private static function scheduledEvent(int $taskId, OrchestrationAction $action): ?array
    {
        return match (true) {
            $action instanceof ScheduleTask => [
                'type' => 'taskScheduled',
                'taskId' => $taskId,
                'name' => $action->name,
                'input' => $action->input,
                'taskExecutionId' => $action->taskExecutionId,
            ],
            $action instanceof CreateChildWorkflow => [
                'type' => 'childWorkflowInstanceCreated',
                'taskId' => $taskId,
                'name' => $action->name,
                'instanceId' => $action->instanceId,
            ],
            $action instanceof CreateTimer,
            $action instanceof CreateEventTimeout,
            $action instanceof CreateActivityRetryTimer,
            $action instanceof CreateChildWorkflowRetryTimer => [
                'type' => 'timerCreated',
                'taskId' => $taskId,
                'fireAt' => $action->fireAt,
            ],
            $action instanceof PostponeContinueAsNew => [
                'type' => 'timerCreated',
                'taskId' => $taskId,
                'origin' => $action::NAME,
            ],
            $action instanceof StartIndependentWorkflow => [
                'type' => 'detachedWorkflowInstanceCreated',
                'taskId' => $taskId,
                'instanceId' => $action->instanceId,
            ],
            default => null,
        };
    }

    /**
     * @param array<int, OrchestrationAction> $actions
     * @return array<int, OrchestrationAction>
     */
    private static function terminalActions(array $actions): array
    {
        return array_filter(
            $actions,
            static fn(OrchestrationAction $action): bool => $action instanceof CompleteOrchestration
                || $action instanceof \Dapr\Workflow\Internal\Action\ContinueAsNew,
        );
    }
}
