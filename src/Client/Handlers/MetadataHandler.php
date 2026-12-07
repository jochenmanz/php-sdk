<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\MetadataResponse;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Concurrency\Await;
use Dapr\Helpers\JsonHelper;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

class MetadataHandler
{
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    /**
     * The sidecar's metadata: app ID, registered components, actors and subscriptions.
     *
     * @throws \Dapr\Exceptions\DaprException when the sidecar cannot report it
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
        return PromiseHandler::handle(
            $this->transport->request('GET', '/v1.0/metadata'),
            fn(ResponseInterface $response): MetadataResponse => $this->parseMetadata(
                $response->getBody()->getContents(),
            ),
        );
    }

    /**
     * Sets a custom attribute on the sidecar's metadata.
     *
     * @throws \Dapr\Exceptions\DaprException when the sidecar refuses it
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
