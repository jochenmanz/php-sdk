<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use GuzzleHttp\Client;
use Psr\Log\LoggerInterface;

class SidecarHandler
{
    public function __construct(
        private Client $httpClient,
        private LoggerInterface $logger,
    ) {}

    public function isHealthy(): bool
    {
        try {
            $result = $this->httpClient->get('/v1.0/healthz');
            return $result->getStatusCode() === 204;
        } catch (\Throwable $e) {
            $this->logger->debug('Sidecar health check failed: {message}', ['message' => $e->getMessage()]);
            return false;
        }
    }

    public function awaitSidecarStarted(int $retryIntervalMs = 500, int $maxRetries = 10): void
    {
        for ($i = 0; $i < $maxRetries; $i++) {
            if ($this->isHealthy()) {
                return;
            }

            if ($retryIntervalMs < 0) {
                throw new \ValueError('Retry interval must be non-negative');
            }

            usleep($retryIntervalMs * 1000);
        }

        throw new \RuntimeException(
            "Sidecar did not become healthy after {$maxRetries} retries (interval: {$retryIntervalMs}ms)",
        );
    }

    public function createShutdownHandler(): callable
    {
        return fn(): \Psr\Http\Message\ResponseInterface => $this->httpClient->post('/v1.0/shutdown');
    }
}
