<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Replay;

use Dapr\Exceptions\TaskCancelled;
use Dapr\Workflow\FailureDetails;
use Dapr\Workflow\Internal\Action\CompleteOrchestration;
use Dapr\Workflow\Internal\Action\ContinueAsNew;
use Dapr\Workflow\Internal\Action\FailOrchestration;
use Dapr\Workflow\Internal\Action\PostponeContinueAsNew;
use Dapr\Workflow\Internal\Action\TerminateOrchestration;
use Dapr\Workflow\Internal\ContinueAsNewException;
use Dapr\Workflow\Internal\History\HistoryEvent;
use Dapr\Workflow\Internal\Worker\PropagatedHistories;
use Dapr\Workflow\Internal\Worker\WorkflowVersion;
use Dapr\Workflow\NonDeterministicWorkflowException;
use Dapr\Workflow\PropagatedHistory;
use Dapr\Workflow\WorkflowContext;
use Throwable;

/**
 * Runs a workflow function by event-sourcing replay, and turns the outcome into the answer for Dapr.
 *
 * Every turn executes the function from the start, on a fiber of its own. Tasks that history has the outcome of resolve at
 * once, so the function goes on; the first one without an outcome ends the turn.
 *
 * @phpstan-import-type PropagatedChunk from PropagatedHistories
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity — a turn can end in many ways
class OrchestrationExecutor
{
    /** The latest run of the workflow function, which its `WorkflowContext` talks to. */
    public private(set) Replay $replay;

    /** Runs the function; its tasks wait there. */
    public private(set) WorkflowFiber $fiber;

    /** @var list<PropagatedHistory>|null */
    private ?array $decodedHistory = null;

    /**
     * @param string $executionId `WorkflowRequest.executionId`, which tells the generations apart when history has no
     *                            time for the start
     * @param ?string $version the named version that the orchestrator implements
     * @param ?array{chunks: list<PropagatedChunk>} $propagatedHistory message with what the caller of the workflow has shared
     */
    public function __construct(
        private readonly string $instanceId,
        private readonly string $executionId = '',
        private readonly ?string $version = null,
        private readonly ?array $propagatedHistory = null,
    ) {
        $this->replay = $this->emptyReplay();
    }

    /**
     * Execute an orchestrator with history replay. Each call allocates a fresh `Replay`, so no state
     * (including custom status) carries over from earlier calls on the same executor.
     *
     * @param callable $orchestrator The workflow function
     * @param mixed    $input        Workflow input
     * @param list<HistoryEvent> $pastEvents History events to replay
     * @param list<HistoryEvent> $newEvents New events to process
     */
    public function execute(
        callable $orchestrator,
        mixed $input,
        array $pastEvents = [],
        array $newEvents = [],
    ): OrchestrationResult {
        $history = RecordedHistory::of($pastEvents, $newEvents);
        $this->replay = new Replay(
            $this->instanceId,
            RecordedHistory::generation([...$pastEvents, ...$newEvents]) ?? $this->executionId,
            $this->version,
            $history,
            new ReplayClock(
                RecordedHistory::startTime([...$pastEvents, ...$newEvents]),
                RecordedHistory::hasStarted($pastEvents),
            ),
        );
        if ($history->isTerminated) {
            return new OrchestrationResult([new TerminateOrchestration($history->terminationOutput)]);
        }

        $completion = null;
        try {
            $completion = $this->run($orchestrator, $input);
        } catch (ContinueAsNewException) { // @mago-expect lint:no-empty-catch-clause — the replay has noted the request, also when the workflow swallows this exception
        } catch (TaskCancelled $cancelled) {
            throw $cancelled;
        } catch (Throwable $failure) {
            // While suspended, the workflow cannot finish yet; the failure will recur on resume. A mismatch with history
            // comes before the exception that the workflow made of it.
            if (!$history->isSuspended) {
                throw $this->replay->schedule->mismatch ?? $failure;
            }
        }
        $this->replay->clock->stopReplaying();

        return $this->answer($completion);
    }

    /**
     * The answer for a workflow that failed. The workflows it has started before still start: it already has their IDs.
     */
    public function failed(Throwable $failure): OrchestrationResult
    {
        $schedule = $this->replay->schedule;
        // After a mismatch nobody knows what the workflow meant to start, or how far it got.
        $isMismatch = $failure instanceof NonDeterministicWorkflowException;
        $starts = $isMismatch ? [] : $schedule->pendingStarts();
        $id = $starts === [] ? 0 : $schedule->freeTaskId();

        return new OrchestrationResult(
            $starts + [$id => new FailOrchestration(FailureDetails::fromThrowable($failure))],
            $isMismatch ? null : $this->replay->customStatus,
        );
    }

    /**
     * Decoded only when the workflow asks for it, because it can be large and arrives with every turn.
     *
     * @return list<PropagatedHistory>
     */
    public function propagatedHistory(): array
    {
        return $this->decodedHistory ??= PropagatedHistories::fromMessage($this->propagatedHistory);
    }

    /**
     * The code that the last {@see execute()} call ran.
     */
    public function version(): WorkflowVersion
    {
        return $this->replay->version();
    }

    /**
     * Runs the workflow function until it ends or waits for a task without an outcome.
     *
     * @return ?CompleteOrchestration null when it waits
     */
    private function run(callable $orchestrator, mixed $input): ?CompleteOrchestration
    {
        $context = new WorkflowContext($this->instanceId, $this);
        $this->fiber = new WorkflowFiber($this->instanceId, static fn(): mixed => $orchestrator($context, $input));
        try {
            while (($task = $this->fiber->next()) !== null) {
                // A settled task returns its cached outcome without touching the clock or history.
                if (!$task->isCompleted() && !$this->replay->resolver->resolve($task)) {
                    return null;
                }
            }

            return new CompleteOrchestration($this->fiber->output());
        } finally {
            $this->close($this->fiber);
        }
    }

    /**
     * Closing a function that waits runs its `finally` blocks, although the workflow has not left them yet. An empty
     * replay takes what they ask for, and errors are dropped. Real ones surface when a later turn gets there.
     */
    private function close(WorkflowFiber $fiber): void
    {
        $turn = $this->replay;
        $clock = new ReplayClock($turn->clock->now(), isReplaying: true);
        $this->replay = $this->emptyReplay($clock);
        try {
            $fiber->close(function () use ($clock): void {
                $this->replay = $this->emptyReplay($clock);
            });
        } catch (TaskCancelled $cancelled) {
            throw $cancelled;
        } catch (Throwable) { // @mago-expect lint:no-empty-catch-clause — see above
        } finally {
            $this->replay = $turn;
        }
    }

    /**
     * @param ReplayClock $clock says "replaying" to a function that is being closed, so that `isReplaying()` guards logs there too
     */
    private function emptyReplay(ReplayClock $clock = new ReplayClock()): Replay
    {
        return new Replay($this->instanceId, $this->executionId, $this->version, clock: $clock);
    }

    /**
     * What the turn asks of Dapr after the workflow function has paused or ended.
     */
    private function answer(?CompleteOrchestration $completion): OrchestrationResult
    {
        $replay = $this->replay;
        // A suspended workflow emits no actions; its next turn after resume produces the same result.
        if ($replay->history->isSuspended) {
            return new OrchestrationResult(customStatus: $replay->customStatus);
        }
        if ($replay->schedule->mismatch !== null) {
            throw $replay->schedule->mismatch;
        }
        if ($completion !== null || $replay->continuation !== null) {
            $replay->assertNothingLeftInHistory();
        }
        if ($replay->continuation !== null) {
            return $this->continuing($replay->continuation);
        }
        if ($completion !== null) {
            $replay->schedule->finish($completion);
        }

        return new OrchestrationResult($replay->schedule->pendingActions, $replay->customStatus);
    }

    /**
     * Continue-as-new discards scheduled actions and custom status, and carries unconsumed events forward. Workflows
     * started in this turn have to be saved first, so the workflow then continues in the next turn.
     */
    private function continuing(ContinueAsNew $continuation): OrchestrationResult
    {
        $replay = $this->replay;
        $starts = $replay->schedule->pendingStarts();
        if ($starts === []) {
            return new OrchestrationResult([$continuation->carrying($replay->events->unconsumed())]);
        }
        $starts[$replay->schedule->freeTaskId()] = new PostponeContinueAsNew($replay->clock->now());

        return new OrchestrationResult($starts, $replay->customStatus);
    }
}
