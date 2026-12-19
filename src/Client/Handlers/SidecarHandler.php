<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Concurrency\Await;
use Dapr\Concurrency\Concurrent;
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
     * Whether the sidecar answers `/v1.0/healthz` with `204`. An unreachable sidecar or an error answer is unhealthy,
     * not an exception. A task cancelled while it waits still gets {@see \Dapr\Exceptions\TaskCancelled}.
     */
    public function isHealthy(): bool
    {
        try {
            return $this->probeHealth();
        } catch (DaprException $e) {
            // Only the sidecar's own failures count as unhealthy: a cancellation must reach the caller
            $this->logger->debug('Sidecar health check failed: {message}', ['message' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Asks the sidecar once whether it is healthy. {@see isHealthy()} and {@see awaitSidecarStarted()} both go through
     * it, so a subclass overrides readiness here: it answers whether the sidecar is healthy and throws a
     * {@see DaprException} when it cannot be asked (the last such failure is the cause of the readiness timeout).
     *
     * @throws DaprException when the sidecar cannot be reached or answers with an error status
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
     * Polls `/v1.0/healthz` until the sidecar reports healthy.
     *
     * @throws SidecarUnavailable when it is still unhealthy after `$maxRetries` attempts (at least one)
     */
    public function awaitSidecarStarted(int $retryIntervalMs = 500, int $maxRetries = 10): void
    {
        if ($retryIntervalMs < 0) {
            throw new \ValueError('Retry interval must be non-negative');
        }

        $lastFailure = null;
        // At least one probe; a pause only between two of them, none after the last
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
            "Sidecar did not become healthy after {$maxRetries} retries (interval: {$retryIntervalMs}ms)",
            previous: $lastFailure,
        );
    }

    /**
     * Asks the sidecar to shut down now.
     *
     * @throws DaprException when the sidecar refuses or cannot be reached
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
     * Returns a callable that calls {@see shutdown()}, for a long-running worker to register on exit (for example with
     * `register_shutdown_function()`), so the sidecar does not outlive the app.
     *
     * The callable logs a failed shutdown instead of throwing: nothing can handle an exception at exit. A task that
     * is cancelled while the shutdown waits still gets {@see \Dapr\Exceptions\TaskCancelled}.
     *
     * @return callable(): void
     */
    public function createShutdownHandler(): callable
    {
        return function (): void {
            try {
                $this->shutdown();
            } catch (DaprException $failure) {
                // Registered with register_shutdown_function(): an exception there is a fatal error at exit. Only the
                // sidecar's own failures are logged: a cancellation must reach the caller
                $this->logger->error('Sidecar shutdown failed: {message}', ['message' => $failure->getMessage()]);
            }
        };
    }
}
