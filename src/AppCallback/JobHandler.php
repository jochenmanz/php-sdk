<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

/**
 * Handles triggered jobs, either one named job or, registered as the catch-all, every job without its own handler.
 *
 * A `Closure` with the same parameter and return shape is accepted wherever a handler is registered.
 */
interface JobHandler
{
    /**
     * Throwing returns `500`, which fails the trigger. Whether it is retried depends on the scheduler's failure policy.
     */
    public function handle(JobEvent $event): void;
}
