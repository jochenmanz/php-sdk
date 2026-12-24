<?php

declare(strict_types=1);

namespace Dapr\Client\Internal\Transport;

/**
 * A {@see SidecarTransport} reporting whether the scheduler polls its calls so tasks can suspend.
 * Transports not implementing this (or returning `false`) block all other tasks while waiting.
 *
 * @internal
 */
interface PollableTransport extends SidecarTransport
{
    public function isPolled(): bool;
}
