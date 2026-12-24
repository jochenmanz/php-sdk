<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Internal\ResponseJson;
use Dapr\Client\Internal\Transport\SidecarTransport;
use Dapr\Client\MetadataResponse;
use Dapr\Client\RegisteredActor;
use Dapr\Client\RegisteredComponent;
use Dapr\Concurrency\Internal\Await;
use Dapr\Exceptions\DaprException;

final class MetadataHandler
{
    /**
     * @internal use the property of {@see \Dapr\Client\DaprClient}
     */
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    /**
     * @throws DaprException when the sidecar fails to report metadata
     */
    public function get(): MetadataResponse
    {
        $data = ResponseJson::decode(
            Await::response($this->transport, 'GET', '/v1.0/metadata'),
            'a JSON object with lists of typed actors and named components',
            static fn(array $data): bool => (
                ResponseJson::optional($data, ['id' => ['string'], 'extended' => ['array']])
                && ResponseJson::listOfRecords($data, 'actors', ['type'], ['count' => ['int']])
                && ResponseJson::listOfRecords($data, 'components', ['name', 'type'], ['version' => ['string']])
            ),
        );

        /** @var array{
         *     id?: string,
         *     actors?: list<array{type: string, count?: int}>,
         *     extended?: array<string, mixed>,
         *     components?: list<array{name: string, type: string, version?: string}>
         * } $data
         */

        // Dapr omits zero-valued fields (e.g., an actor count of 0).
        return new MetadataResponse(
            id: $data['id'] ?? '',
            actors: array_map(
                static fn(array $actor): RegisteredActor => new RegisteredActor(
                    type: $actor['type'],
                    count: $actor['count'] ?? 0,
                ),
                $data['actors'] ?? [],
            ),
            extended: $data['extended'] ?? [],
            components: array_map(
                static fn(array $component): RegisteredComponent => new RegisteredComponent(
                    name: $component['name'],
                    type: $component['type'],
                    version: $component['version'] ?? '',
                ),
                $data['components'] ?? [],
            ),
        );
    }

    /**
     * Sets a custom metadata attribute of the sidecar, reported by {@see get()} under `extended`.
     *
     * @throws DaprException when the sidecar rejects the update
     */
    public function set(string $key, string $value): void
    {
        Await::response($this->transport, 'PUT', '/v1.0/metadata/' . PathSegment::encode($key, 'key'), [
            'body' => $value,
            'headers' => ['Content-Type' => 'text/plain'],
        ]);
    }
}
