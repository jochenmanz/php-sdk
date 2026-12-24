<?php

declare(strict_types=1);

namespace Dapr\Worker\Internal;

use Closure;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Keeps what one event, actor call or work item leaves behind in the services of the app away from the next one: a closed
 * Doctrine entity manager, stale entities, or the customer of the last event.
 *
 * Services are shared by everything that runs at the same time, so they are reset once nothing runs.
 *
 * @internal
 */
final class WorkScope
{
    private int $running = 0;

    /**
     * @param ?Closure(): mixed $reset null when the app has nothing to reset
     */
    public function __construct(
        private readonly ?Closure $reset = null,
        private readonly LoggerInterface $logger = new NullLogger(),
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
        $this->running++;
        try {
            return $work();
        } finally {
            if (--$this->running === 0) {
                $this->reset();
            }
        }
    }

    private function reset(): void
    {
        try {
            if ($this->reset !== null) {
                ($this->reset)();
            }
        } catch (Throwable $failure) {
            // The work is done, and its result must still reach the sidecar.
            $this->logger->error('The services of the app could not be reset: {message}', [
                'message' => $failure->getMessage(),
                'exception' => $failure,
            ]);
        }
    }
}
