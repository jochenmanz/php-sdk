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
 * Per-process scheduler driving {@see Concurrent::all()} and {@see Concurrent::race()} tasks: polls HTTP client
 * cURL multi handles and resumes tasks as their awaited operations settle.
 *
 * PHP's cURL extension provides no readiness callback, so polling is required. A top-level `all()` or `race()`
 * polls in a loop until its group settles; host event loops (Revolt, ReactPHP, Swoole) call {@see pump()} from a
 * periodic timer instead.
 *
 * Limits: non-polled transports (custom Guzzle clients or PHP builds without `ext-curl`) block all tasks; blocking
 * calls inside a host loop stall that loop; cancellation cannot interrupt waits inside foreign fibers (`async()`,
 * `new Fiber`); and the scheduler shares Guzzle's process-wide promise queue.
 */
// @mago-expect lint:too-many-methods — one public entry per `Concurrent` operation (`all`, `race`, `delay`) alongside host hooks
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
     * @internal
     */
    public function attach(Ticker $ticker): void
    {
        $this->tickers[$ticker] = true;
    }

    /**
     * @return PromiseInterface<null, mixed>
     *
     * @internal use {@see Concurrent::delay()}
     */
    public function delay(float $seconds): PromiseInterface
    {
        return $this->delays->after($seconds);
    }

    public function liveTasks(): int
    {
        return $this->registry->count();
    }

    /**
     * @internal
     */
    public function current(): ?Task
    {
        return $this->registry->current();
    }

    /**
     * Returns the current task if suspension is permitted, or `null` inside a {@see withoutSuspending()} section.
     *
     * @internal
     */
    public function suspendable(): ?Task
    {
        return $this->holds->isHeld() ? null : $this->registry->current();
    }

    /**
     * Executes `$section` with suspension disabled so every SDK wait inside it (client calls, `Concurrent::delay()`,
     * nested groups) blocks instead. Required for PHP property hooks, whose recursion guard stays active while the
     * fiber is suspended.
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

    public function pump(): int
    {
        foreach ($this->tickers as $ticker => $_) {
            $ticker->tick();
        }
        Utils::queue()->run();

        // Completed tasks can unblock their parents and settled promises can trigger follow-up work; drain until idle.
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
        // Inside withoutSuspending(), avoid spawning fibers: pumping them would resume held siblings mid-section.
        if ($this->holds->isHeld()) {
            return Internal\SuspensionHolds::allInTurn($closures);
        }
        $group = $this->run(new Group(), $closures);

        return $group->phase() === GroupPhase::Failed ? throw $group->failure() : $group->results();
    }

    /**
     * @param array<array-key, \Closure> $closures
     *
     * @return mixed first successful result; a failure before any success is thrown once siblings settle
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

    /**
     * Returns whether a host event loop is driving {@see pump()}. Tickers must not block on network I/O when hosted,
     * or they would stall the event loop.
     *
     * @internal
     */
    public function isHosted(): bool
    {
        return $this->waiter->isInstalled();
    }

    public function inFlight(): int
    {
        $total = 0;
        foreach ($this->tickers as $ticker => $_) {
            $total += $ticker->inFlight();
        }

        return $total;
    }
}
