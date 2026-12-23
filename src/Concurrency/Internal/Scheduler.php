<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\HostDriver;
use Fiber;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;

/**
 * Per-process scheduler driving {@see Concurrent::all()} and {@see Concurrent::race()} tasks: polls HTTP client
 * cURL multi handles and resumes tasks as their awaited operations settle.
 *
 * PHP's cURL extension provides no readiness callback, so polling is required. A top-level `all()` or `race()`
 * polls in a loop until its group settles; host event loops (Revolt, ReactPHP, Swoole) call {@see pump()} from a
 * periodic timer instead, through {@see HostDriver}.
 *
 * Limits: transports that are not a `PollableTransport` block all tasks; blocking
 * calls inside a host loop stall that loop; cancellation cannot interrupt waits inside foreign fibers (`async()`,
 * `new Fiber`); and the scheduler shares Guzzle's process-wide promise queue.
 *
 * @internal
 */
// @mago-expect lint:too-many-methods — one public entry per `Concurrent` operation (`all`, `race`, `delay`) alongside host hooks
final class Scheduler
{
    private static ?self $instance = null;

    /** @var \WeakMap<Ticker, true> all but the delays */
    private \WeakMap $tickers;
    private TaskRegistry $registry;
    private HostWaiter $waiter;
    private TaskRunner $tasks;
    private DelayClock $delays;
    private SuspensionHolds $holds;
    private IdleWait $idle;

    private function __construct()
    {
        $this->tickers = new \WeakMap();
        $this->holds = new SuspensionHolds();
        $this->registry = new TaskRegistry();
        $this->waiter = new HostWaiter();
        $this->tasks = new TaskRunner($this->registry, $this->waiter);
        $this->delays = new DelayClock();
        $this->idle = new IdleWait();
    }

    public static function get(): self
    {
        return self::$instance ??= new self();
    }

    public function attach(Ticker $ticker): void
    {
        $this->tickers[$ticker] = true;
    }

    /**
     * @return PromiseInterface<null, mixed>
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
     * Returns the current task if suspension is permitted, or `null` inside a {@see withoutSuspending()} section.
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
        $this->delays->tick();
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

    private function pumpOrWait(): void
    {
        if ($this->pump() > 0) {
            $this->idle->reset();

            return;
        }
        $this->idle->wait($this->tickers, $this->delays->untilNext());
    }

    /**
     * @param array<array-key, \Closure> $closures
     *
     * @return array<array-key, mixed>
     */
    public function all(array $closures): array
    {
        if ($closures === []) {
            return [];
        }
        // Inside withoutSuspending(), avoid spawning fibers: pumping them would resume held siblings mid-section.
        if ($this->holds->isHeld()) {
            return SuspensionHolds::allInTurn($closures);
        }
        $group = $this->run(new Group(), $closures);

        return $group->phase() === GroupPhase::Failed ? throw $group->failure() : $group->results();
    }

    /**
     * @param array<array-key, \Closure> $closures
     *
     * @return mixed first successful result; a failure before any success is thrown once siblings settle
     */
    public function race(array $closures): mixed
    {
        if ($closures === []) {
            throw new \InvalidArgumentException('race() needs at least one closure.');
        }
        if ($this->holds->isHeld()) {
            return SuspensionHolds::raceInTurn($closures);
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
            if ($parent->cancellation() === Cancellation::Requested) {
                $this->tasks->cancelGroup($group);
            }
            $parent->suspendOn($group);
            Fiber::suspend();
        }
        if (!$group->isSettled()) {
            $this->waiter->await($group, $this->pumpOrWait(...), $this->tasks->cancelGroup(...));
        }

        return $group;
    }

    /**
     * @param (?\Closure(\Closure(\Closure(): void): void): void) $waiter see {@see HostDriver::setWaiter()}
     */
    public function setWaiter(?\Closure $waiter): void
    {
        $this->waiter->set($waiter);
    }

    public function inFlight(): int
    {
        $total = $this->delays->inFlight();
        foreach ($this->tickers as $ticker => $_) {
            $total += $ticker->inFlight();
        }

        return $total;
    }
}
