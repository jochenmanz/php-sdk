<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

use Fiber;

/**
 * The {@see \Dapr\Concurrency\Scheduler::withoutSuspending()} sections each fiber has open. They count per fiber, so a
 * section in one fiber (a host loop's request, a task) never makes another fiber block.
 *
 * @internal
 */
final class SuspensionHolds
{
    /** @var \WeakMap<Fiber, int> */
    private \WeakMap $fibers;

    /** The sections open outside any fiber. */
    private int $main = 0;

    public function __construct()
    {
        $this->fibers = new \WeakMap();
    }

    /**
     * @template T
     *
     * @param \Closure(): T $section
     *
     * @return T
     */
    public function hold(\Closure $section): mixed
    {
        $fiber = Fiber::getCurrent();
        $this->add($fiber, 1);
        try {
            return $section();
        } finally {
            $this->add($fiber, -1);
        }
    }

    /** Whether the current fiber (or the main program) is inside a section. */
    public function isHeld(): bool
    {
        $fiber = Fiber::getCurrent();

        return ($fiber === null ? $this->main : $this->fibers[$fiber] ?? 0) > 0;
    }

    /**
     * {@see \Dapr\Concurrency\Scheduler::all()} inside a section: the closures run in turn in the held fiber.
     *
     * @param array<array-key, \Closure> $closures
     *
     * @return array<array-key, mixed>
     */
    public static function allInTurn(array $closures): array
    {
        return array_map(static fn(\Closure $closure): mixed => $closure(), $closures);
    }

    /**
     * {@see \Dapr\Concurrency\Scheduler::race()} inside a withoutSuspending() section: the first closure to succeed wins, in order; when all fail,
     * the first failure is thrown.
     *
     * @param array<array-key, \Closure> $closures
     */
    public static function raceInTurn(array $closures): mixed
    {
        $failure = null;
        foreach ($closures as $closure) {
            try {
                return $closure();
            } catch (\Throwable $error) {
                $failure ??= $error;
            }
        }

        throw $failure ?? new \LogicException('race() needs at least one closure.');
    }

    private function add(?Fiber $fiber, int $delta): void
    {
        if ($fiber === null) {
            $this->main += $delta;

            return;
        }
        $count = ($this->fibers[$fiber] ?? 0) + $delta;
        if ($count === 0) {
            unset($this->fibers[$fiber]);

            return;
        }
        $this->fibers[$fiber] = $count;
    }
}
