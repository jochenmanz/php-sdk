<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal\Http2;

use Closure;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use Throwable;

/**
 * Notifies all waiters once when a stream or connection ends.
 *
 * @internal
 */
final class EndSignal
{
    /** @var PromiseInterface<null, mixed>|null null until the end */
    private ?PromiseInterface $outcome = null;

    /** @var list<Promise> */
    private array $waiting = [];

    /**
     * @param Closure(PromiseInterface): void $wait drives the connection until the promise is settled
     */
    public function __construct(
        private readonly Closure $wait,
    ) {}

    /**
     * @return PromiseInterface<null, mixed> fulfilled on graceful close, rejected on failure
     */
    public function promise(): PromiseInterface
    {
        if ($this->outcome !== null) {
            return $this->outcome;
        }
        // Allocate a separate promise per caller so cancelling one task does not cancel other waiters.
        $wait = $this->wait;
        /** @var Promise<null, mixed> $promise */
        $promise = new Promise(static function () use (&$promise, $wait): void {
            if ($promise instanceof PromiseInterface) {
                $wait($promise);
            }
        });
        $this->waiting[] = $promise;

        return $promise;
    }

    /**
     * @param Throwable|null $failure null on graceful close
     */
    public function give(?Throwable $failure): void
    {
        if ($this->outcome !== null) {
            return;
        }
        /** @var Promise<null, mixed> $outcome */
        $outcome = new Promise();
        $this->outcome = $outcome;
        [$waiting, $this->waiting] = [$this->waiting, []];
        foreach ([$outcome, ...$waiting] as $promise) {
            if ($promise->getState() !== PromiseInterface::PENDING) {
                continue; // cancelled, with the task that waited
            }
            $failure === null ? $promise->resolve(null) : $promise->reject($failure);
        }
    }
}
