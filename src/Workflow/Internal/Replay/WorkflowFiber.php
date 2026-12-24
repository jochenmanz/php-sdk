<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Replay;

use Closure;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Workflow\Internal\Task\ResolvableTask;
use Fiber;
use Generator;
use LogicException;
use Throwable;
use WeakReference;

/**
 * Runs the workflow function of one turn on a fiber of its own, so that {@see \Dapr\Workflow\Task::await()} can end the
 * turn from any depth of calls.
 *
 * @internal
 */
final class WorkflowFiber
{
    /** So often may a workflow wait where it cannot, before it is taken for a loop that never ends. */
    private const int PATIENCE = 1_000;

    private WorkflowFiberPhase $phase = WorkflowFiberPhase::Running;

    /**
     * Null once the turn is over. The workflow holds this object through its tasks, so it would keep itself alive otherwise.
     *
     * @var Fiber<void, void, mixed, mixed>|null
     */
    private ?Fiber $fiber;

    private readonly int $fiberId;

    /** The first wrong way to wait. It fails the workflow, even if the workflow swallows the exception. */
    private ?LogicException $misuse = null;

    private int $refusedWaits = 0;

    /**
     * @param Closure(): mixed $workflow
     */
    public function __construct(
        private readonly string $instanceId,
        Closure $workflow,
    ) {
        $this->fiber = new Fiber($workflow);
        $this->fiberId = spl_object_id($this->fiber);
    }

    /**
     * Runs the workflow function until it waits for a task or returns.
     *
     * @return ?ResolvableTask null when it has returned
     *
     * @throws Throwable what the function has thrown
     */
    public function next(): ?ResolvableTask
    {
        try {
            // @mago-expect analysis:mixed-assignment — other libraries suspend with values of their own
            $waitsFor = $this->fiber?->isStarted() ? $this->fiber->resume() : $this->fiber?->start();
            while ($this->fiber?->isSuspended() && !$waitsFor instanceof ResolvableTask) {
                // The error appears at the call that has suspended the workflow, which an event loop could wake up later.
                $this->refuse();
                $waitsFor = $this->fiber->throw($this->misuse(
                    'Something other than await() has suspended the workflow, for example Amp\delay() or a client call '
                    . 'under an event loop. Workflows wait only with await(). Do everything else in an activity.',
                ));
            }
        } catch (TaskCancelled $cancelled) {
            throw $cancelled;
        } catch (Throwable $failure) {
            throw $this->misuse ?? $failure;
        }
        if ($this->misuse !== null) {
            throw $this->misuse;
        }

        return $waitsFor instanceof ResolvableTask ? $waitsFor : null;
    }

    /**
     * What the workflow function has returned.
     */
    public function output(): mixed
    {
        // @mago-expect analysis:mixed-assignment — a workflow may return anything
        $output = $this->fiber?->getReturn();
        if ($output instanceof Generator) {
            throw new LogicException('The workflow has returned a generator. ' . WorkflowFunction::INSTEAD_OF_YIELD);
        }

        return $output;
    }

    /**
     * Called in the workflow: ends the turn, or comes back once the task has an outcome.
     *
     * @return bool false when the task will not get one, because the turn is over and only `finally` blocks still run. PHP
     *              cannot suspend them; its error would get into a `catch` of the workflow, which would then go on.
     *
     * @throws LogicException when the caller is not the workflow that has created the task
     */
    public function await(ResolvableTask $task): bool
    {
        // The workflow must not get its own fiber into a variable here: PHP could not close it at the end of the turn.
        $isWorkflow = Fiber::getCurrent() !== null && spl_object_id(Fiber::getCurrent()) === $this->fiberId;
        if ($isWorkflow && $this->phase === WorkflowFiberPhase::Running) {
            if (!$task->isCompleted()) {
                Fiber::suspend($task);
            }

            return true;
        }
        $this->refuse();
        if ($isWorkflow && $this->phase === WorkflowFiberPhase::Closing) {
            return $this->refusedWaits < self::PATIENCE
                ? false
                : throw new LogicException('A finally block of the workflow waits in a loop, although the turn is over.');
        }

        throw $this->misuse(
            'await() works only in the workflow function and the functions that it calls directly, not in another fiber, '
            . 'such as in Concurrent::all() or Amp\async(), and not after the workflow. To wait for several tasks at once, '
            . 'use $context->whenAll([...])->await().',
        );
    }

    /**
     * Ends the turn. PHP runs the open `finally` blocks of a workflow that waits, and drops the rest of it.
     *
     * @throws Throwable what these blocks have thrown
     */
    public function close(): void
    {
        $this->phase = WorkflowFiberPhase::Closing;
        $isOpen = $this->fiber?->isSuspended() === true;
        $rest = $this->fiber === null ? null : WeakReference::create($this->fiber);
        try {
            $this->fiber = null;
            if ($isOpen && $rest?->get() !== null) {
                gc_collect_cycles(); // the workflow holds its own fiber, but its `finally` blocks must run now
            }
        } finally {
            $this->phase = WorkflowFiberPhase::Closed;
        }
    }

    private function misuse(string $message): LogicException
    {
        $misuse = new LogicException($message);
        if ($this->phase === WorkflowFiberPhase::Running) {
            $this->misuse ??= $misuse;
        }

        return $misuse;
    }

    /**
     * Counts the waits that cannot work. A workflow that catches every error and tries again would block the worker for
     * ever, and PHP has no error that it cannot catch. Only the end of the process stops it.
     */
    private function refuse(): void
    {
        if (++$this->refusedWaits < 2 * self::PATIENCE) {
            return;
        }
        // Not through the logger of the app, which might want to suspend this fiber.
        error_log(
            "[dapr] Workflow {$this->instanceId} catches every error and waits again in an endless loop, in a finally block or "
            . 'in another fiber. This process ends now, because nothing else can stop the loop. Correct the workflow: no '
            . 'finally block may wait in a loop.',
        );
        if (!headers_sent()) {
            http_response_code(500);
        }
        exit(1); // no `catch` or `finally` runs any more
    }
}
