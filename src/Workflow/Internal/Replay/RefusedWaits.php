<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Replay;

/**
 * Counts how often a workflow has waited in a turn where it cannot, and stops an endless loop of it.
 *
 * A workflow that catches every error and tries again would block the worker for ever. PHP has no error that code cannot
 * catch, so only the end of the process stops it.
 *
 * @internal
 */
final class RefusedWaits
{
    /** From here on each wait gets an error, which ends a `finally` block that polls. */
    private const int UNTIL_ERROR = 1_000;

    /** So many that it is no cleanup of a long list, whose errors the workflow catches one by one. */
    private const int UNTIL_EXIT = 100_000;

    private int $count = 0;

    public function __construct(
        private readonly string $instanceId,
    ) {}

    /**
     * @return bool whether the workflow seems to wait in a loop, so that it should get an error now
     */
    public function add(): bool
    {
        $this->count++;
        if ($this->count >= self::UNTIL_EXIT) {
            $this->endProcess();
        }

        return $this->count >= self::UNTIL_ERROR;
    }

    private function endProcess(): never
    {
        // Not through the logger of the app, which might want to suspend the fiber.
        error_log(
            "[dapr] Workflow {$this->instanceId} waits in an endless loop, in a finally block or in another fiber, and catches "
            . 'every error. This process ends now, because nothing else can stop the loop. Change the workflow so that no '
            . 'finally block waits in a loop.',
        );
        if (!headers_sent()) {
            http_response_code(500);
        }
        try {
            exit(1); // no `catch` or `finally` of the workflow runs any more
        } catch (\Throwable) {
            // Under Swoole, exit() throws an exception that the workflow would catch too, but no code can catch a fatal error. A
            // signal is no way out: Linux ignores a SIGKILL that process 1 of a container sends to itself.
            exit(str_repeat('x', PHP_INT_MAX >> 1)); // more memory than there can be
        }
    }
}
