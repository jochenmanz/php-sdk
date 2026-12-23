<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Await;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\SidecarUnavailable;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class SidecarHandler
{
    public function __construct(
        private SidecarTransport $transport,
        private LoggerInterface $logger = new NullLogger(),
    ) {}

    /**
     * Returns whether `/v1.0/healthz` responds with `204`. Unreachable sidecars and error responses return `false`
     * instead of throwing; {@see \Dapr\Exceptions\TaskCancelled} still propagates.
     */
    public function isHealthy(): bool
    {
        try {
            return $this->probeHealth();
        } catch (DaprException $e) {
            // Treat only sidecar errors as unhealthy; let TaskCancelled propagate.
            $this->logger->debug('Sidecar health check failed: {message}', ['message' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Performs a single health probe. Both {@see isHealthy()} and {@see awaitSidecarStarted()} delegate here so
     * subclasses can customize readiness checks (throw {@see DaprException} when unreachable; the last failure is
     * attached as the timeout's previous exception).
     *
     * @throws DaprException when the sidecar is unreachable or returns an error status
     */
    protected function probeHealth(): bool
    {
        return Await::on($this->isHealthyRequest(), $this->transport);
    }

    /**
     * @return PromiseInterface<bool>
     */
    private function isHealthyRequest(): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request('GET', '/v1.0/healthz'),
            static fn(ResponseInterface $response): bool => $response->getStatusCode() === 204,
        );
    }

    /**
     * @throws SidecarUnavailable when still unhealthy after `$maxRetries` attempts (minimum 1)
     */
    public function awaitSidecarStarted(int $retryIntervalMs = 500, int $maxRetries = 10): void
    {
        if ($retryIntervalMs < 0) {
            throw new \ValueError('Retry interval must be non-negative');
        }

        $lastFailure = null;
        $attempts = max(1, $maxRetries);
        for ($i = 0; $i < $attempts; $i++) {
            if ($i > 0) {
                Concurrent::delay($retryIntervalMs / 1000);
            }
            try {
                if ($this->probeHealth()) {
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
     * @throws DaprException when the sidecar rejects the request or is unreachable
     */
    public function shutdown(): void
    {
        Await::on($this->shutdownRequest(), $this->transport);
    }

    /**
     * @return PromiseInterface<ResponseInterface>
     */
    private function shutdownRequest(): PromiseInterface
    {
        return PromiseHandler::handle($this->transport->request('POST', '/v1.0/shutdown'));
    }

    /**
     * Returns a shutdown callback wrapping {@see shutdown()}, suitable for `register_shutdown_function()` so the
     * sidecar stops when a worker exits.
     *
     * Logs failures instead of throwing (exceptions cannot be handled at shutdown); {@see \Dapr\Exceptions\TaskCancelled}
     * still propagates.
     *
     * @return callable(): void
     */
    public function createShutdownHandler(): callable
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
