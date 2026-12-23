<?php

declare(strict_types=1);

namespace Dapr\Worker\Internal;

use InvalidArgumentException;

/**
 * Options of the console commands that run a worker.
 *
 * @internal
 */
final readonly class WorkerOptions
{
    /** The app's base URL, or null to run in-process. */
    public ?string $url;

    /** Null for the worker's default. */
    public ?int $concurrency;

    /**
     * @throws InvalidArgumentException when concurrency is not a number
     */
    public function __construct(mixed $dispatch, mixed $concurrency)
    {
        $this->url = is_string($dispatch) && $dispatch !== '' ? $dispatch : null;
        $limit = $concurrency === null ? null : filter_var($concurrency, FILTER_VALIDATE_INT);
        $this->concurrency = $limit === false
            ? throw new InvalidArgumentException('The concurrency must be a number')
            : $limit;
    }
}
