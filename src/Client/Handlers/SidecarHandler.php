<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Internal\Transport\SidecarTransport;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Await;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\SidecarUnavailable;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class SidecarHandler
{
    /**
     * @internal use the property of {@see \Dapr\Client\DaprClient}
     */
    public function __construct(
        private SidecarTransport $transport,
        private LoggerInterface $logger = new NullLogger(),
    ) {}

    /**
     * Returns whether the sidecar is ready. With an `--app-port`, that includes the app listening. Unreachable sidecars and
     * error responses return `false` instead of throwing; {@see \Dapr\Exceptions\TaskCancelled} still propagates.
     */
    public function isHealthy(): bool
    {
        try {
            return $this->probeHealth('/v1.0/healthz');
        } catch (DaprException $e) {
            // Treat only sidecar errors as unhealthy; let TaskCancelled propagate.
            $this->logger->debug('Sidecar health check failed: {message}', ['message' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Performs a single health probe. Both {@see isHealthy()} and {@see awaitStarted()} delegate here so
     * subclasses can customize readiness checks (throw {@see DaprException} when unreachable; the last failure is
     * attached as the timeout's previous exception).
     *
     * @throws DaprException when the sidecar is unreachable or returns an error status
     */
    protected function probeHealth(string $path): bool
    {
        return Await::response($this->transport, 'GET', $path)->getStatusCode() === 204;
    }

    /**
     * Waits until the sidecar accepts calls, probing it every `$retryIntervalMs` milliseconds. It does not wait for the app,
     * so an app can call this before it serves requests. Actors and workflows need the app as well.
     *
     * @throws SidecarUnavailable when still unhealthy after `$maxAttempts` attempts (minimum 1)
     */
    public function awaitStarted(int $retryIntervalMs = 500, int $maxAttempts = 10): void
    {
        if ($retryIntervalMs < 0) {
            throw new \ValueError('Retry interval must be non-negative');
        }

        $lastFailure = null;
        $attempts = max(1, $maxAttempts);
        for ($i = 0; $i < $attempts; $i++) {
            if ($i > 0) {
                Concurrent::delay($retryIntervalMs / 1000);
            }
            try {
                if ($this->probeHealth('/v1.0/healthz/outbound')) {
                    return;
                }
            } catch (DaprException $failure) {
                $lastFailure = $failure;
            }
        }

        throw new SidecarUnavailable(
            "Sidecar did not become healthy after {$attempts} attempts (interval: {$retryIntervalMs}ms)",
            previous: $lastFailure,
        );
    }

    /**
     * Stops the sidecar.
     *
     * @throws DaprException when the sidecar rejects the request or is unreachable
     */
    public function shutdown(): void
    {
        Await::response($this->transport, 'POST', '/v1.0/shutdown');
    }

    /**
     * Returns a shutdown callback wrapping {@see shutdown()}, suitable for `register_shutdown_function()` so the
     * sidecar stops when a worker exits.
     *
     * Logs failures instead of throwing (exceptions cannot be handled at shutdown); {@see \Dapr\Exceptions\TaskCancelled}
     * still propagates.
     *
     * @return \Closure(): void
     */
    public function createShutdownHandler(): \Closure
    {
        return function (): void {
            try {
                $this->shutdown();
            } catch (DaprException $failure) {
                // Throwing inside register_shutdown_function() causes a fatal error; log only sidecar errors so
                // TaskCancelled propagates.
                $this->logger->error('Sidecar shutdown failed: {message}', ['message' => $failure->getMessage()]);
            }
        };
    }
}
