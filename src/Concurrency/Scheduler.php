<?php

declare(strict_types=1);

namespace Dapr\Concurrency;

use Dapr\Concurrency\Internal\Group;
use Dapr\Concurrency\Internal\GroupPhase;
use Dapr\Concurrency\Internal\Task;
use Dapr\Concurrency\Internal\TaskRegistry;
use Dapr\Concurrency\Internal\TaskRunner;
use Dapr\Concurrency\Internal\Ticker;
use Fiber;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;

/**
 * The one scheduler of the process. It starts the tasks of {@see Concurrent::all()}, polls the HTTP clients' cURL
 * handles and resumes each task when the call it waits on has settled.
 *
 * PHP's cURL extension offers no readiness callback, so something has to poll. A top-level `all()` does that itself
 * until its group has ended. A host that runs its own loop (Revolt, ReactPHP, Swoole) calls {@see pump()} from a
 * periodic timer instead.
 *
 * Known limits: a call the scheduler cannot poll (a Guzzle client you supplied yourself) is waited on blockingly,
 * which stalls every task; a blocking call inside a host loop stalls that loop; cancellation cannot reach a wait that
 * a foreign fiber (`async()`, `new Fiber`) is suspended on; the scheduler uses Guzzle's process-wide promise queue.
 */
final class Scheduler
{
    private static ?self $instance = null;

    /** @var \WeakMap<Ticker, true> */
    private \WeakMap $tickers;
    private TaskRegistry $registry;
    private TaskRunner $tasks;

    private function __construct()
    {
        $this->tickers = new \WeakMap();
        $this->registry = new TaskRegistry();
        $this->tasks = new TaskRunner($this->registry);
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
        if ($advanced === 0 && $this->inFlight() === 0) {
            $advanced += $this->waitForUnpolledPromise();
        }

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
        $group = new Group();
        $this->tasks->launch($group, $closures);
        $this->join($group);

        return $group->phase() === GroupPhase::Failed ? throw $group->failure() : $group->results();
    }

    /** Waits for the group from inside a task (suspend) or from outside (pump until it has ended). */
    private function join(Group $group): void
    {
        if ($group->isSettled()) {
            return;
        }
        $parent = $this->current();
        if ($parent !== null) {
            $parent->suspendOn($group);
            Fiber::suspend();

            return;
        }
        try {
            while (!$group->isSettled()) {
                $advanced = $this->pump();
                if ($advanced === 0) {
                    usleep(300); // do not spin while only a retry delay runs
                }
            }
        } catch (\Throwable $failure) {
            $this->tasks->cancelGroup($group);
            throw $failure;
        }
    }

    /** The calls started through the clients this scheduler polls that have not settled; a host timer may stop at 0. */
    public function inFlight(): int
    {
        $total = 0;
        foreach ($this->tickers as $ticker => $_) {
            $total += $ticker->inFlight();
        }

        return $total;
    }

    /**
     * Nothing is in flight in any client the scheduler polls, yet tasks wait: their promises come from a client it
     * cannot poll, such as one supplied by the caller. Waiting on one blocks, which settles it.
     */
    private function waitForUnpolledPromise(): int
    {
        $task = $this->registry->waitingOnPromise();
        if ($task === null) {
            return 0;
        }
        try {
            $promise = $task->suspendedOn();
            if ($promise instanceof PromiseInterface) {
                $promise->wait();
            }
        } catch (\Throwable $failure) {
            // The task meets the failure when it resumes and waits on the settled promise again.
            unset($failure);
        }
        $this->tasks->advance($task);

        return 1;
    }
}
