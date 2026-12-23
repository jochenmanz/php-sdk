<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\Internal\ResponseJson;
use Dapr\Client\MetadataResponse;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Concurrency\Internal\Await;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

class MetadataHandler
{
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    /**
     * @throws \Dapr\Exceptions\DaprException when the sidecar fails to report metadata
     */
    public function get(): MetadataResponse
    {
        return Await::on($this->getRequest(), $this->transport);
    }

    /**
     * @return PromiseInterface<\Dapr\Client\MetadataResponse>
     */
    private function getRequest(): PromiseInterface
    {
        return PromiseHandler::handle($this->transport->request('GET', '/v1.0/metadata'), $this->parseMetadata(...));
    }

    /**
     * @throws \Dapr\Exceptions\DaprException when the sidecar rejects the update
     */
    public function set(string $key, string $value): void
    {
        Await::on($this->setRequest($key, $value), $this->transport);
    }

    /**
     * @return PromiseInterface<null>
     */
    private function setRequest(string $key, string $value): PromiseInterface
    {
        $key = PathSegment::encode($key, 'key');
        return PromiseHandler::handle($this->transport->request('PUT', "/v1.0/metadata/{$key}", [
            'body' => $value,
            'headers' => ['Content-Type' => 'text/plain'],
        ]), static fn(ResponseInterface $response): null => null);
    }

    private function parseMetadata(ResponseInterface $response): MetadataResponse
    {
        $data = ResponseJson::decode(
            $response,
            'a JSON object with lists of typed actors and named components',
            static fn(array $data): bool => (
                ResponseJson::optional($data, ['id' => ['string'], 'extended' => ['array']])
                && ResponseJson::listOfRecords($data, 'actors', ['type'], ['count' => ['int']])
                && ResponseJson::listOfRecords($data, 'components', ['name', 'type'], ['version' => ['string']])
            ),
        );

        /** @var array{
         *     id?: string,
         *     actors?: array<array-key, array{type: string, count?: int}>,
         *     extended?: array<array-key, mixed>,
         *     components?: array<array-key, array{name: string, type: string, version?: string}>
         * } $data
         */

        // Dapr omits zero-valued fields (e.g., an actor count of 0).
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
