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
// @mago-expect lint:cyclomatic-complexity — a wait can be right, too late, or in the wrong place
final class WorkflowFiber
{
    /** The one that runs right now; a task that is not its own cannot name it. */
    private static ?self $running = null;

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

    private readonly RefusedWaits $refused;

    /** @var (Closure(): void)|null only while the turn closes, because it refers back to this object */
    private ?Closure $forget = null;

    /**
     * @param Closure(): mixed $workflow
     */
    public function __construct(string $instanceId, Closure $workflow)
    {
        $this->fiber = new Fiber($workflow);
        $this->fiberId = spl_object_id($this->fiber);
        $this->refused = new RefusedWaits($instanceId);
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
        $fiber = $this->openFiber();
        $outer = self::$running; // a workflow that waits for a group may let the worker run another turn
        self::$running = $this;
        try {
            // @mago-expect analysis:mixed-assignment — other libraries suspend with values of their own
            $waitsFor = $fiber->isStarted() ? $fiber->resume() : $fiber->start();
            while ($fiber->isSuspended() && !$waitsFor instanceof ResolvableTask) {
                $this->refused->add();
                // The error appears at the call that has suspended the workflow, which an event loop could wake up later.
                // @mago-expect analysis:mixed-assignment — as above
                $waitsFor = $fiber->throw($this->misuse(
                    'Something other than await() has suspended the workflow, for example Amp\delay() or a client call '
                    . 'under an event loop. Workflows wait only with await(). Do everything else in an activity.',
                ));
            }
        } catch (TaskCancelled $cancelled) {
            throw $cancelled;
        } catch (Throwable $failure) {
            throw $this->misuse ?? $failure;
        } finally {
            self::$running = $outer;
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
        $output = $this->openFiber()->getReturn();
        if ($output instanceof Generator) {
            throw WorkflowFunction::outdated('The workflow function returns a generator.');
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
        $isWorkflow = $this->isCurrent();
        if ($isWorkflow && $this->phase === WorkflowFiberPhase::Running) {
            if (!$task->belongsTo($this)) {
                $this->refused->add();
                throw $this->misuse(
                    'A task in whenAll() or whenAny() is from another workflow or from an earlier turn. Do not keep tasks '
                    . 'outside the workflow function.',
                );
            }
            if (!$task->isCompleted()) {
                Fiber::suspend($task);
            }

            return true;
        }
        $isLoop = $this->refused->add();
        if ($isWorkflow && $this->phase === WorkflowFiberPhase::Closing) {
            if ($this->forget !== null) {
                ($this->forget)();
            }
            return $isLoop
                ? throw new LogicException(
                    'A finally block of the workflow waits in a loop, although the turn is over.',
                )
                : false;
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
     * @param Closure(): void $forget drops what they have asked for, so that a loop in them does not fill the memory
     *
     * @throws Throwable what these blocks have thrown
     */
    public function close(Closure $forget): void
    {
        $this->forget = $forget;
        $this->phase = WorkflowFiberPhase::Closing;
        $fiber = WeakReference::create($this->openFiber());
        $isWaiting = $this->openFiber()->isSuspended();
        try {
            $this->fiber = null;
            if ($isWaiting && $fiber->get() !== null) {
                gc_collect_cycles(); // the workflow holds its own fiber, but its `finally` blocks must run now
            }
        } finally {
            $this->phase = WorkflowFiberPhase::Closed;
            $this->forget = null;
        }
    }

    private function misuse(string $message): LogicException
    {
        $misuse = new LogicException($message);
        if ($this->phase === WorkflowFiberPhase::Running) {
            $this->misuse ??= $misuse;
        }
        if (self::$running !== null && ($this->phase === WorkflowFiberPhase::Closed || self::$running->isCurrent())) {
            self::$running->misuse ??= $misuse; // the task is not from this workflow or not from this turn
        }

        return $misuse;
    }

    /**
     * Not part of await(): the workflow must not get its own fiber into a variable, or PHP could not close it.
     */
    private function isCurrent(): bool
    {
        $current = Fiber::getCurrent();

        return $current !== null && spl_object_id($current) === $this->fiberId;
    }

    /**
     * @return Fiber<void, void, mixed, mixed>
     */
    private function openFiber(): Fiber
    {
        return $this->fiber ?? throw new LogicException('The turn of the workflow is over.');
    }
}
