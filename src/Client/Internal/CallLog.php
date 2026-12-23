<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * Writes one debug line per call to the sidecar.
 *
 * @internal
 */
final readonly class CallLog
{
    public function __construct(
        private LoggerInterface $logger,
    ) {}

    /**
     * @param string $path without the query, whose values may be private (state metadata, configuration keys)
     * @param int $started from `hrtime(true)`
     */
    public function ended(string $method, string $path, int $started, mixed $outcome): void
    {
        $context = [
            'method' => $method,
            'uri' => $path,
            'status' => $outcome instanceof ResponseInterface ? $outcome->getStatusCode() : null,
            'ms' => round((hrtime(true) - $started) / 1e6, 1),
        ];
        if ($outcome instanceof ResponseInterface) {
            $this->logger->debug('Dapr {method} {uri} answered {status} in {ms} ms', $context);

            return;
        }
        $this->logger->debug('Dapr {method} {uri} failed after {ms} ms: {error}', [
            ...$context,
            'error' => get_debug_type($outcome),
        ]);
    }
}
