<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

/**
 * Coordinates an optional host-loop waiter and dispatches settlement wake callbacks after a scheduler pump drains.
 *
 * @internal
 */
final class HostWaiter
{
    /** @var (?\Closure(\Closure(\Closure(): void): void): void) */
    private ?\Closure $waiter = null;
    /** @var list<\Closure(): void> */
    private array $pendingWakes = [];

    /**
     * @param (?\Closure(\Closure(\Closure(): void): void): void) $waiter
     */
    public function set(?\Closure $waiter): void
    {
        $this->waiter = $waiter;
    }

    /**
     * Waits for a top-level group using the host waiter when installed, falling back to pumping until settled.
     * If the waiter or pump throws, cancels the group and drives cleanup to settlement before rethrowing.
     *
     * @param \Closure(): int $pump
     * @param \Closure(Group): void $cancel
     */
    public function await(Group $group, \Closure $pump, \Closure $cancel): void
    {
        try {
            if ($this->waiter !== null) {
                try {
                    ($this->waiter)($group->onSettled(...));
                } finally {
                    $group->clearSettledListeners();
                }
            }
            $this->pumpUntilSettled($group, $pump);
        } catch (\Throwable $failure) {
            $cancel($group);
            $this->pumpUntilSettled($group, $pump);
            throw $failure;
        }
    }

    public function enqueueFrom(Group $group): void
    {
        foreach ($group->takeSettledListeners() as $listener) {
            $this->pendingWakes[] = $listener;
        }
    }

    /**
     * Dispatches wake callbacks one at a time so one failing callback cannot skip the others or surface in an
     * unrelated group.
     */
    public function notifyAll(): void
    {
        while ($this->pendingWakes !== []) {
            $wakes = $this->pendingWakes;
            $this->pendingWakes = [];
            foreach ($wakes as $wake) {
                try {
                    $wake();
                } catch (\Throwable) {
                    // A broken host wake callback must not strand other settled groups or fail an unrelated pump().
                    continue;
                }
            }
        }
    }

    /**
     * @param \Closure(): int $pump
     */
    private function pumpUntilSettled(Group $group, \Closure $pump): void
    {
        while (!$group->isSettled()) {
            if ($pump() > 0) {
                continue;
            }
            usleep(300); // do not spin while only a retry delay runs
        }
    }
}
