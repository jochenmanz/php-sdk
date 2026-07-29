<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\MetadataResponse;
use Dapr\Helpers\JsonHelper;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

class MetadataHandler
{
    public function __construct(
        private Client $httpClient,
        private PromiseHandler $promiseHandler,
    ) {}

    public function getMetadata(): ?MetadataResponse
    {
        return $this->getMetadataAsync()->wait(true);
    }

    public function getMetadataAsync(): PromiseInterface
    {
        return $this->promiseHandler->handle(
            $this->httpClient->getAsync('/v1.0/metadata'),
            fn(ResponseInterface $response): MetadataResponse => $this->parseMetadata($response->getBody()->getContents()),
            fn(\Throwable $exception): null => null,
        );
    }

    private function parseMetadata(string $json): MetadataResponse
    {
        $data = JsonHelper::decode($json);

        return new MetadataResponse(
            id: $data['id'] ?? '',
            actors: array_map(
                fn(array $actor): \Dapr\Client\RegisteredActor => new \Dapr\Client\RegisteredActor(
                    type: $actor['type'],
                    count: $actor['count'],
                ),
                $data['actors'] ?? [],
            ),
            extended: $data['extended'] ?? [],
            components: array_map(
                fn(array $component): \Dapr\Client\RegisteredComponent => new \Dapr\Client\RegisteredComponent(
                    name: $component['name'],
                    type: $component['type'],
                    version: $component['version'],
                ),
                $data['components'] ?? [],
            ),
        );
    }
}
