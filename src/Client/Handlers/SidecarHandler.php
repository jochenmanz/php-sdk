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

    public function getMetadata(): ?\stdClass
    {
        try {
            $result = $this->httpClient->get('/v1.0/metadata');
            return json_decode($result->getBody()->getContents());
        } catch (\Throwable $e) {
            $this->logger->debug('Sidecar metadata request failed: {message}', ['message' => $e->getMessage()]);
            return null;
        }
    }

    public function createShutdownHandler(): callable
    {
        return fn(): \Psr\Http\Message\ResponseInterface => $this->httpClient->post('/v1.0/shutdown');
    }
}
