<?php

declare(strict_types=1);

namespace Dapr\Worker\Internal;

use Closure;
use Dapr\Exceptions\DaprException;
use Dapr\Grpc\Internal\Channel;

/**
 * What a {@see StreamWorker} does on one connection to the sidecar.
 *
 * @internal
 */
interface StreamSession
{
    /**
     * Opens the streams and processes their messages until they close, or until `$isRunning` returns false and the work
     * in flight has finished.
     *
     * @param Closure(): bool $isRunning
     *
     * @throws DaprException when the connection or a call on it fails
     */
    public function serve(Channel $channel, Closure $isRunning): void;

    /**
     * Wakes idle slots so that they notice a stop. Called on every scheduler tick while the worker drains.
     */
    public function release(): void;

    /**
     * Whether `$failure` will recur on every new connection, so that the worker should exit.
     */
    public function isPermanent(DaprException $failure): bool;
}
