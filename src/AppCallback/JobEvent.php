<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

/**
 * One job trigger delivered to a job handler.
 */
final readonly class JobEvent
{
    /**
     * @param string $name the job's name, percent-decoded
     * @param mixed $data the body decoded from JSON, `null` for an empty body (a job scheduled without data), or the
     *                    body as a string when it is not JSON
     * @param string $body the body exactly as the sidecar sent it
     */
    public function __construct(
        public string $name,
        public mixed $data,
        public string $body,
    ) {}
}
