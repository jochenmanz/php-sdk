<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;

/**
 * The delays of {@see \Dapr\Concurrency\Concurrent::delay()}: each is a promise the scheduler settles once its deadline
 * has passed. Cancelling the promise drops the delay.
 *
 * @internal
 */
final class DelayClock implements Ticker
{
    /** @var array<int, array{float, Promise<null, mixed>}> deadline and promise, by id */
    private array $pending = [];
    private int $nextId = 0;

    /**
     * @return PromiseInterface<null, mixed>
     */
    public function after(float $seconds): PromiseInterface
    {
        $id = $this->nextId++;
        $deadline = self::now() + max(0.0, $seconds);
        $promise = new Promise(
            function () use ($id, $deadline): void {
                // Waited on outside the scheduler: sleep out the rest of the delay
                $remaining = $deadline - self::now();
                if ($remaining > 0) {
                    usleep(max(0, (int) ceil($remaining * 1e6)));
                }
                $this->fire($id);
            },
            function () use ($id): void {
                unset($this->pending[$id]);
            },
        );
        $this->pending[$id] = [$deadline, $promise];

        return $promise;
    }

    #[\Override]
    public function tick(): void
    {
        $now = self::now();
        foreach ($this->pending as $id => [$deadline, $_]) {
            if ($deadline > $now) {
                continue;
            }
            $this->fire($id);
        }
    }

    #[\Override]
    public function inFlight(): int
    {
        return count($this->pending);
    }

    private function fire(int $id): void
    {
        $promise = $this->pending[$id][1] ?? null;
        unset($this->pending[$id]);
        $promise?->resolve(null);
    }

    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }
}
