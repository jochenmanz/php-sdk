<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\SidecarUnavailable;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The sidecar itself: health, readiness and shutdown.
 */
class SidecarHandler
{
    public function __construct(
        private SidecarTransport $transport,
        private LoggerInterface $logger = new NullLogger(),
    ) {}

    /**
     * Whether the sidecar answers `/v1.0/healthz` with `204`. Never throws: an unreachable sidecar is unhealthy.
     */
    public function isHealthy(): bool
    {
        try {
            return $this->isHealthyAsync()->wait(true);
        } catch (\Throwable $e) {
            $this->logger->debug('Sidecar health check failed: {message}', ['message' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * @return PromiseInterface<bool>
     */
    public function isHealthyAsync(): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request('GET', '/v1.0/healthz'),
            static fn(ResponseInterface $response): bool => $response->getStatusCode() === 204,
        );
    }

    /**
     * Polls `/v1.0/healthz` until the sidecar reports healthy.
     *
     * @throws SidecarUnavailable when it is still unhealthy after `$maxRetries` attempts
     */
    public function awaitSidecarStarted(int $retryIntervalMs = 500, int $maxRetries = 10): void
    {
        if ($retryIntervalMs < 0) {
            throw new \ValueError('Retry interval must be non-negative');
        }

        for ($i = 0; $i < $maxRetries; $i++) {
            if ($this->isHealthy()) {
                return;
            }

            usleep($retryIntervalMs * 1000);
        }

        throw new SidecarUnavailable(
            "Sidecar did not become healthy after {$maxRetries} retries (interval: {$retryIntervalMs}ms)",
        );
    }

    /**
     * Asks the sidecar to shut down now, like the JS SDK's `client.sidecar.shutdown()`.
     *
     * @throws DaprException when the sidecar refuses or cannot be reached
     */
    public function shutdown(): void
    {
        $this->shutdownAsync()->wait(true);
    }

    /**
     * @return PromiseInterface<ResponseInterface>
     */
    public function shutdownAsync(): PromiseInterface
    {
        return PromiseHandler::handle($this->transport->request('POST', '/v1.0/shutdown'));
    }

    /**
     * Returns a callable that calls {@see shutdown()}, for a long-running worker to register on exit (for example with
     * `register_shutdown_function()`), so the sidecar does not outlive the app.
     *
     * @return callable(): void
     */
    public function createShutdownHandler(): callable
    {
        return $this->shutdown(...);
    }
}
