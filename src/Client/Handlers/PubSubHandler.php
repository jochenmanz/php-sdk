<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\exceptions\DaprException;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;

class PubSubHandler
{
    public function __construct(
        private Client $httpClient,
        private PromiseHandler $promiseHandler,
    ) {}

    /**
     * @throws DaprException
     */
    public function publishEvent(
        string $pubsubName,
        string $topicName,
        mixed $data,
        array $metadata = [],
        string $contentType = 'application/json',
    ): void {
        $this->publishEventAsync($pubsubName, $topicName, $data, $metadata, $contentType)->wait(true);
    }

    public function publishEventAsync(
        string $pubsubName,
        string $topicName,
        mixed $data,
        array $metadata = [],
        string $contentType = 'application/json',
    ): PromiseInterface {
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $options = [
            'query' => $metadata !== [] ? array_merge(...array_map(
                fn(string $key, mixed $value): array => ["metadata.{$key}" => $value],
                array_keys($metadata),
                $metadata,
            )) : [],
            'body' => $json,
            'headers' => [
                'Content-Type' => $contentType,
            ],
        ];
        $pubsubName = rawurlencode($pubsubName);
        $topicName = rawurlencode($topicName);
        return $this->promiseHandler->handle($this->httpClient->postAsync("/v1.0/publish/{$pubsubName}/{$topicName}", $options));
    }
}
