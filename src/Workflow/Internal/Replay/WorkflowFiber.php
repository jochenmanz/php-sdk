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
    /** Then PHP's error, or a loop in a `finally` block that waits for a condition would never end. */
    private const int WAITS_WHILE_CLOSING = 10_000;

    /** @var WeakMap<Fiber, \stdClass>|null the fibers of workflows, in contrast to those of Concurrent, Amp or the app */
    private static ?WeakMap $all = null;

    /** @var Fiber<void, void, mixed, mixed> */
    private readonly Fiber $fiber;

    /** Has `isReleased` and `waits`. Apart from this object, which would keep the fiber alive as a value of the map. */
    private readonly \stdClass $state;

    private mixed $current;

    /** Ends the workflow even if it catches the error: what it did after that cannot be trusted. */
    private ?LogicException $misuse = null;

    /** @param Closure(): mixed $workflow */
    public function __construct(Closure $workflow)
    {
        $this->fiber = new Fiber($workflow);
        self::$all ??= new WeakMap();
        self::$all[$this->fiber] = $this->state = (object) ['isReleased' => false, 'waits' => 0];
        $this->current = $this->refuseOthers($this->fiber->start());
    }

    /** Called in the workflow: ends the turn, or comes back once the task has an outcome. False if it never gets one. */
    public static function suspendOn(ResolvableTask $task): bool
    {
        $fiber = Fiber::getCurrent();
        if ($fiber === null || !isset(self::$all[$fiber])) {
            throw new LogicException(sprintf(
                'await() was called %s, but works only in the workflow function and the functions it calls directly. '
                . 'To wait for several tasks at once, use $context->whenAll([...])->await(). In a workflow that uses '
                . '"yield", write "yield $task", not "yield from $task->await()".',
                $fiber === null ? 'outside the fiber of a workflow' : 'in another fiber (Concurrent::all(), Amp\async() or new Fiber)',
            ));
        }
        if (self::$all[$fiber]->isReleased && self::$all[$fiber]->waits++ < self::WAITS_WHILE_CLOSING) {
            // A `finally` block waits while PHP closes the fiber. PHP forbids that with an error, which would leave the block
            // and could get into a `catch` of the workflow, which then goes on, even for ever.
            return false;
        }
        // A fiber that holds itself on its own stack is a cycle: its `finally` blocks would run at some later garbage
        // collection instead of at the end of the turn.
        unset($fiber);
        if (!$task->isCompleted()) {
            Fiber::suspend($task);
        }

        return true;
    }

    public function valid(): bool
    {
        if ($this->misuse !== null) {
            throw $this->misuse;
        }

        return !$this->fiber->isTerminated();
    }

    public function current(): mixed
    {
        return $this->current;
    }

    /** await() reads the outcome from the task, also a failure. */
    public function resume(): void
    {
        $this->current = $this->refuseOthers($this->fiber->resume());
    }

    /**
     * The error appears in the workflow, at the call that has suspended it. If the turn only ended here, an event loop could
     * wake the abandoned fiber later.
     */
    private function refuseOthers(mixed $suspended): mixed
    {
        while (!$this->fiber->isTerminated() && !$suspended instanceof ResolvableTask) {
            $suspended = $this->fiber->throw($this->misuse ??= new LogicException(
                'Something other than await() has suspended the workflow, for example Amp\delay() or a client call under an '
                . 'event loop. Workflows wait only with await(); do I/O in an activity.',
            ));
        }

        return $suspended;
    }

    /**
     * The caller drops this object next, so PHP closes the fiber and runs the `finally` blocks of the workflow.
     *
     * @return \WeakReference<Fiber<void, void, mixed, mixed>> to find out whether that has happened
     */
    public function release(): \WeakReference
    {
        $this->state->isReleased = true;

        return \WeakReference::create($this->fiber);
    }

    public function getReturn(): mixed
    {
        return $this->fiber->getReturn();
    }
}
