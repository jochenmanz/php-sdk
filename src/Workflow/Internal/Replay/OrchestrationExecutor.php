<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Replay;

use Dapr\Exceptions\TaskCancelled;
use Dapr\Workflow\ContinueAsNewException;
use Dapr\Workflow\FailureDetails;
use Dapr\Workflow\Internal\Action\CompleteOrchestration;
use Dapr\Workflow\Internal\Action\ContinueAsNew;
use Dapr\Workflow\Internal\Action\FailOrchestration;
use Dapr\Workflow\Internal\Action\PostponeContinueAsNew;
use Dapr\Workflow\Internal\Action\TerminateOrchestration;
use Dapr\Workflow\Internal\History\HistoryEvent;
use Dapr\Workflow\Internal\Task\ResolvableTask;
use Dapr\Workflow\Internal\Worker\PropagatedHistories;
use Dapr\Workflow\Internal\Worker\WorkflowVersion;
use Dapr\Workflow\NonDeterministicWorkflowException;
use Dapr\Workflow\PropagatedHistory;
use Dapr\Workflow\WorkflowContext;
use Generator;
use LogicException;
use Throwable;

/**
 * Runs a workflow function by event-sourcing replay, and turns the outcome into the answer for Dapr.
 *
 * Every turn executes the function from the start. Tasks that history has the outcome of resolve at once, so the
 * function's generator advances past them; the first one without an outcome ends the turn.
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

    /** @var list<PropagatedHistory>|null */
    private ?array $decodedHistory = null;

    /**
     * @param string $executionId `WorkflowRequest.executionId`, which changes on each continue-as-new
     *                            generation to keep generations' task execution IDs distinct.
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
            $this->executionId,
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
        // After a mismatch nobody knows what the workflow meant to start.
        $starts = $failure instanceof NonDeterministicWorkflowException ? [] : $schedule->pendingStarts();
        $id = $starts === [] ? 0 : $schedule->freeTaskId();

        return new OrchestrationResult(
            $starts + [$id => new FailOrchestration(FailureDetails::fromThrowable($failure))],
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
        $generator = new WorkflowFiber(static fn(): mixed => $orchestrator($context, $input));
        if (!$generator->valid()) {
            // @mago-expect analysis:mixed-assignment — the output, or the generator of a workflow that yields
            $output = $generator->getReturn();
            if (!$output instanceof Generator) {
                return new CompleteOrchestration($output);
            }
            $generator = $output;
            unset($output); // or the generator would survive its release below
        }

        // send()/throw() advance the generator directly; foreach would skip yields.
        while ($generator->valid()) {
            // @mago-expect analysis:mixed-assignment — generator yields are validated as Task immediately below
            $task = $generator->current();
            if (!$task instanceof ResolvableTask) {
                throw new LogicException('Orchestrators must only yield tasks returned by the WorkflowContext.');
            }

            // A settled task returns its cached outcome without touching the clock or history.
            if (!$task->isCompleted() && !$this->replay->resolver->resolve($task)) {
                // Releasing a function that waits runs its `finally` blocks, although the workflow has not left them yet.
                // An empty replay takes what they ask for, and errors are dropped, including PHP's ban on yielding there.
                // Real ones surface when a later turn gets there.
                $turn = $this->replay;
                $this->replay = $this->emptyReplay(isReplaying: true);
                try {
                    $fiber = $generator instanceof WorkflowFiber ? $generator->release() : null;
                    unset($generator);
                    if ($fiber?->get() !== null) {
                        gc_collect_cycles(); // the workflow holds its own fiber; its `finally` blocks must run now, not later
                    }
                } catch (TaskCancelled $cancelled) {
                    throw $cancelled;
                } catch (Throwable) { // @mago-expect lint:no-empty-catch-clause — see above
                } finally {
                    $this->replay = $turn;
                }

                return null;
            }

            if ($generator instanceof WorkflowFiber) {
                $generator->resume();
                continue;
            }
            $failure = $task->getException();
            if ($failure !== null) {
                $generator->throw($failure);
                continue;
            }
            $generator->send($task->getResult());
        }

        return new CompleteOrchestration($generator->getReturn());
    }

    /** @param bool $isReplaying what the workflow sees, so that `if (!$context->isReplaying())` guards its `finally` blocks too */
    private function emptyReplay(bool $isReplaying = false): Replay
    {
        return new Replay($this->instanceId, $this->executionId, $this->version, clock: new ReplayClock(isReplaying: $isReplaying));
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
