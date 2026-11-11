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
        // @mago-expect analysis:mixed-return-statement — Guzzle promises erase the callback result type
        return $this->getMetadataAsync()->wait(true);
    }

    public function getMetadataAsync(): PromiseInterface
    {
        return $this->promiseHandler->handle(
            $this->httpClient->getAsync('/v1.0/metadata'),
            fn(ResponseInterface $response): MetadataResponse => $this->parseMetadata(
                $response->getBody()->getContents(),
            ),
            static fn(\Throwable $exception): null => null,
        );
    }

    public function setMetadata(string $key, string $value): bool
    {
        // @mago-expect analysis:mixed-return-statement — Guzzle promises erase the callback result type
        return $this->setMetadataAsync($key, $value)->wait(true);
    }

    public function setMetadataAsync(string $key, string $value): PromiseInterface
    {
        $key = rawurlencode($key);
        return $this->promiseHandler->handle($this->httpClient->putAsync("/v1.0/metadata/{$key}", [
            'body' => $value,
            'headers' => ['Content-Type' => 'text/plain'],
        ]), static fn(ResponseInterface $response): bool => true, static fn(\Throwable $exception): bool => false);
    }

    private function parseMetadata(string $json): MetadataResponse
    {
        // @mago-expect analysis:mixed-assignment — JsonHelper::decode() returns mixed and is narrowed immediately below
        $data = JsonHelper::decode($json);
        if (!is_array($data)) {
            throw new \UnexpectedValueException('Metadata response must decode to an array.');
        }

        /** @var array{
         *     id?: string,
         *     actors?: array<array-key, array{type: string, count?: int}>,
         *     extended?: array<array-key, mixed>,
         *     components?: array<array-key, array{name: string, type: string, version?: string}>
         * } $data
         */

        // Dapr omits zero-valued fields such as an actor count of 0
        return new MetadataResponse(
            id: $data['id'] ?? '',
            actors: array_map(
                static fn(array $actor): \Dapr\Client\RegisteredActor => new \Dapr\Client\RegisteredActor(
                    type: $actor['type'],
                    count: $actor['count'] ?? 0,
                ),
                $data['actors'] ?? [],
            ),
            extended: $data['extended'] ?? [],
            components: array_map(
                static fn(array $component): \Dapr\Client\RegisteredComponent => new \Dapr\Client\RegisteredComponent(
                    name: $component['name'],
                    type: $component['type'],
                    version: $component['version'] ?? '',
                ),
                $data['components'] ?? [],
            ),
        );
    }
}
