<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Replay;

use Closure;
use Dapr\Workflow\Internal\Task\ResolvableTask;
use Fiber;
use LogicException;
use WeakMap;

/**
 * EXPERIMENT: a workflow function on its own fiber, with the part of the generator's interface that the executor uses.
 *
 * @internal
 */
final class WorkflowFiber
{
    /** @var WeakMap<Fiber, true>|null the fibers of workflows, in contrast to those of Concurrent, Amp or the app */
    private static ?WeakMap $all = null;

    /** @var Fiber<void, void, mixed, mixed> */
    private readonly Fiber $fiber;

    private mixed $current;

    /** @param Closure(): mixed $workflow */
    public function __construct(Closure $workflow)
    {
        $this->fiber = new Fiber($workflow);
        self::$all ??= new WeakMap();
        self::$all[$this->fiber] = true;
        $this->current = $this->fiber->start();
    }

    /** Called in the workflow: ends the turn, or comes back once the task has an outcome. */
    public static function suspendOn(ResolvableTask $task): void
    {
        $fiber = Fiber::getCurrent();
        if ($fiber === null || !isset(self::$all[$fiber])) {
            throw new LogicException(sprintf(
                'await() was called %s, but works only in the workflow function and the functions it calls directly. '
                . 'To wait for several tasks at once, use $context->whenAll([...])->await(). In a workflow that uses '
                . '"yield", write "yield $task".',
                $fiber === null ? 'outside a running workflow' : 'in another fiber (Concurrent::all(), Amp\async() or new Fiber)',
            ));
        }
        // A fiber that holds itself on its own stack is a cycle: its `finally` blocks would run at some later garbage
        // collection instead of at the end of the turn.
        unset($fiber);
        if (!$task->isCompleted()) {
            Fiber::suspend($task);
        }
    }

    public function valid(): bool
    {
        return !$this->fiber->isTerminated();
    }

    public function current(): ResolvableTask
    {
        return $this->current instanceof ResolvableTask ? $this->current : throw new LogicException(
            'Something other than await() has suspended the workflow, for example Amp\delay() or a client call under an '
            . 'event loop. Workflows wait only with await(); do I/O in an activity.',
        );
    }

    /** await() reads the outcome from the task, also a failure. */
    public function resume(): void
    {
        $this->current = $this->fiber->resume();
    }

    public function getReturn(): mixed
    {
        return $this->fiber->getReturn();
    }
}
