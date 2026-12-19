<?php

declare(strict_types=1);

namespace Dapr\Concurrency;

use Dapr\Concurrency\Internal\DelayClock;
use Dapr\Concurrency\Internal\Group;
use Dapr\Concurrency\Internal\GroupCompletion;
use Dapr\Concurrency\Internal\GroupPhase;
use Dapr\Concurrency\Internal\HostWaiter;
use Dapr\Concurrency\Internal\Task;
use Dapr\Concurrency\Internal\TaskRegistry;
use Dapr\Concurrency\Internal\TaskRunner;
use Dapr\Concurrency\Internal\Ticker;
use Fiber;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;

/**
 * The one scheduler of the process. It starts the tasks of {@see Concurrent::all()} and {@see Concurrent::race()},
 * polls the HTTP clients' cURL handles and resumes each task when the call it waits on has settled.
 *
 * PHP's cURL extension offers no readiness callback, so something has to poll. A top-level `all()` or `race()` does
 * that itself until its group has ended. A host that runs its own loop (Revolt, ReactPHP, Swoole) calls {@see pump()}
 * from a periodic timer instead.
 *
 * Known limits: a call the scheduler cannot poll (a Guzzle client you supplied yourself, or a PHP without ext-curl) is
 * waited on blockingly, which stalls every task; a blocking call inside a host loop stalls that loop; cancellation
 * cannot reach a wait that a foreign fiber (`async()`, `new Fiber`) is suspended on; the scheduler uses Guzzle's
 * process-wide promise queue.
 */
// @mago-expect lint:too-many-methods — one public entry per `Concurrent` operation (`all`, `race`, `delay`) beside the host hooks
final class Scheduler
{
    private static ?self $instance = null;

    /** @var \WeakMap<Ticker, true> */
    private \WeakMap $tickers;
    private TaskRegistry $registry;
    private HostWaiter $waiter;
    private TaskRunner $tasks;
    private DelayClock $delays;

    private Internal\SuspensionHolds $holds;

    private function __construct()
    {
        $this->tickers = new \WeakMap();
        $this->holds = new Internal\SuspensionHolds();
        $this->registry = new TaskRegistry();
        $this->waiter = new HostWaiter();
        $this->tasks = new TaskRunner($this->registry, $this->waiter);
        $this->delays = new DelayClock();
        $this->tickers[$this->delays] = true;
    }

    public static function get(): self
    {
        return self::$instance ??= new self();
    }

    /**
     * Polls the ticker on every pump for as long as it lives.
     *
     * @internal
     */
    public function attach(Ticker $ticker): void
    {
        $this->tickers[$ticker] = true;
    }

    /**
     * A promise that settles after the delay, once the scheduler polls past the deadline.
     *
     * @return PromiseInterface<null, mixed>
     *
     * @internal use {@see Concurrent::delay()}
     */
    public function delay(float $seconds): PromiseInterface
    {
        return $this->delays->after($seconds);
    }

    /** The number of tasks that have not ended: 0 when nothing is running or waiting for cleanup. */
    public function liveTasks(): int
    {
        return $this->registry->count();
    }

    /**
     * The task whose fiber is executing, or null for code outside any task (and inside a foreign fiber).
     *
     * @internal
     */
    public function current(): ?Task
    {
        return $this->registry->current();
    }

    /**
     * The task a wait may suspend: the current one, unless a {@see withoutSuspending()} section is open.
     *
     * @internal
     */
    public function suspendable(): ?Task
    {
        return $this->holds->isHeld() ? null : $this->registry->current();
    }

    /**
     * Runs `$section` so that every SDK wait inside it (a client call, `Concurrent::delay()`, a nested group) blocks
     * instead of suspending the task. For code PHP must not see suspended, such as a property hook, whose recursion
     * guard stays up while its fiber is suspended.
     *
     * @template T
     *
     * @param \Closure(): T $section
     *
     * @return T
     *
     * @internal
     */
    public function withoutSuspending(\Closure $section): mixed
    {
        return $this->holds->hold($section);
    }

    /**
     * One scheduling round: polls the clients, runs the promise callbacks and advances every task that can go on.
     * Cheap to call; a host calls it from a short periodic timer.
     *
     * @return int how many tasks it advanced
     */
    public function pump(): int
    {
        foreach ($this->tickers as $ticker => $_) {
            $ticker->tick();
        }
        Utils::queue()->run();

        // A finished task can make its parent ready, and settled promises the next call: go on until nothing can
        // advance without another tick.
        $advanced = 0;
        do {
            $round = $this->tasks->advanceReady();
            Utils::queue()->run();
            $advanced += $round;
        } while ($round > 0);
        $this->waiter->notifyAll();

        return $advanced;
    }

    /**
     * @param array<array-key, \Closure> $closures
     *
     * @return array<array-key, mixed>
     *
     * @internal use {@see Concurrent::all()}
     */
    public function all(array $closures): array
    {
        if ($closures === []) {
            return [];
        }
        // Inside a withoutSuspending() section no task may run in a fiber of its own: waiting for one would pump the
        // scheduler and resume the held fiber's siblings in the middle of the section. The closures run in turn instead.
        if ($this->holds->isHeld()) {
            return Internal\SuspensionHolds::allInTurn($closures);
        }
        $group = $this->run(new Group(), $closures);

        return $group->phase() === GroupPhase::Failed ? throw $group->failure() : $group->results();
    }

    /**
     * @param array<array-key, \Closure> $closures
     *
     * @return mixed the first success; a failure before any success is thrown once the siblings have ended
     *
     * @internal use {@see Concurrent::race()}
     */
    public function race(array $closures): mixed
    {
        if ($closures === []) {
            throw new \InvalidArgumentException('race() needs at least one closure.');
        }
        if ($this->holds->isHeld()) {
            return Internal\SuspensionHolds::raceInTurn($closures);
        }
        $group = $this->run(new Group(GroupCompletion::First), $closures);

        return array_first($group->phase() === GroupPhase::Failed ? throw $group->failure() : $group->results());
    }

    /**
     * Launches the group's tasks and waits until it has settled, from inside a task (nested) or at top level.
     *
     * @param array<array-key, \Closure> $closures
     */
    private function run(Group $group, array $closures): Group
    {
        $this->tasks->launch($group, $closures);
        $parent = $group->isSettled() ? null : $this->suspendable();
        if ($parent !== null) {
            $parent->suspendOn($group);
            Fiber::suspend();
        }
        if (!$group->isSettled()) {
            $this->waiter->await($group, $this->pump(...), $this->tasks->cancelGroup(...));
        }

        return $group;
    }

    /**
     * Installs how a top-level {@see Concurrent::all()} or {@see Concurrent::race()} waits for its group to settle, so a host event loop
     * (Revolt, ReactPHP, Swoole) can suspend the caller and drive {@see pump()} from a periodic timer instead of
     * blocking in a busy loop. Pass `null` to restore the default blocking loop.
     *
     * The waiter receives `$whenSettled`: calling `$whenSettled($wake)` arranges for `$wake` to run from {@see pump()}
     * after the group has ended and Guzzle's promise queue has drained (or immediately if the group already ended).
     * `$wake` must schedule the host resumption through its own event loop rather than resuming synchronously inside
     * `pump()`. Every registered callback is invoked independently. If the waiter returns before the group settles —
     * for instance when called outside the host loop — the scheduler falls back to its own pump loop.
     *
     * @param (?\Closure(\Closure(\Closure(): void): void): void) $waiter
     */
    public function setWaiter(?\Closure $waiter): void
    {
        $this->waiter->set($waiter);
    }

    /** The calls started through the clients this scheduler polls, and the pending delays, that have not settled; a host timer may stop at 0. */
    public function inFlight(): int
    {
        $total = 0;
        foreach ($this->tickers as $ticker => $_) {
            $total += $ticker->inFlight();
        }

        return $total;
    }
}
