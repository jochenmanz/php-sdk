<?php

declare(strict_types=1);

namespace Dapr\Worker\Internal;

use Closure;
use Dapr\Concurrency\Concurrent;
use Dapr\Exceptions\TaskCancelled;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Keeps what one event, actor call or work item leaves behind in the services of the app away from the next one: a closed
 * Doctrine entity manager, stale entities, or the customer of the last event.
 *
 * Services are shared by everything that runs at the same time, so they are reset once nothing runs. If work overlaps all the
 * time, new work is held back now and then to get there.
 *
 * @internal
 */
final class WorkScope
{
    private const float PAUSE = 0.005;

    private int $running = 0;

    private bool $isResetting = false;

    /** When the first work ended whose traces are still there, or the last attempt to hold back work. */
    private ?float $usedSince = null;

    /**
     * @param ?Closure(): mixed $reset null when the app has nothing to reset
     * @param ?float $holdAfter seconds without a reset after which new work is held back; null where running work may depend on
     *                          new work, as an actor that waits for another one
     * @param float $holdFor seconds that new work waits at most, because running work may take long
     */
    public function __construct(
        private readonly ?Closure $reset = null,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly ?float $holdAfter = null,
        private readonly float $holdFor = 2.0,
    ) {}

    /**
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     */
    public function run(Closure $work): mixed
    {
        if ($this->reset === null) {
            return $work();
        }
        while ($this->isResetting || $this->isHeldBack()) {
            Concurrent::delay(self::PAUSE);
        }
        $this->running++;
        try {
            return $work();
        } finally {
            $this->running--;
            $this->usedSince ??= self::now();
            if ($this->running === 0) {
                $this->reset($this->reset);
            }
        }
    }

    private function isHeldBack(): bool
    {
        if ($this->holdAfter === null || $this->usedSince === null || $this->running === 0) {
            return false;
        }
        $used = self::now() - $this->usedSince;
        if ($used > ($this->holdAfter + $this->holdFor)) {
            $this->usedSince = self::now();

            return false;
        }

        return $used > $this->holdAfter;
    }

    /**
     * @param Closure(): mixed $reset
     */
    private function reset(Closure $reset): void
    {
        $this->isResetting = true;
        try {
            $reset();
        } catch (TaskCancelled $cancelled) {
            throw $cancelled;
        } catch (Throwable $failure) {
            // The work is done, and its result must still reach the sidecar.
            $this->logger->error('The services of the app could not be reset: {message}', [
                'message' => $failure->getMessage(),
                'exception' => $failure,
            ]);
        } finally {
            $this->isResetting = false;
            $this->usedSince = null;
        }
    }

    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }
}
