<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use GuzzleHttp\Client;

class SidecarHandler
{
    public function __construct(
        private Client $httpClient,
    ) {}

    public function isHealthy(): bool
    {
        try {
            $result = $this->httpClient->get('/v1.0/healthz');
            return $result->getStatusCode() === 204;
        } catch (\Throwable) {
            return false;
        }
    }

    public function getMetadata(): ?\stdClass
    {
        try {
            $result = $this->httpClient->get('/v1.0/metadata');
            return json_decode($result->getBody()->getContents());
        } catch (\Throwable) {
            return null;
        }
    }

    public function createShutdownHandler(): callable
    {
        return fn(): \Psr\Http\Message\ResponseInterface => $this->httpClient->post('/v1.0/shutdown');
    }
}
