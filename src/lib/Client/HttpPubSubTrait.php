<?php

declare(strict_types=1);

namespace Dapr\Client;

use Dapr\Deserialization\IDeserializer;
use Dapr\exceptions\DaprException;
use Dapr\Serialization\ISerializer;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;

/**
 * Trait HttpPubSubTrait
 * @package Dapr\Client
 */
trait HttpPubSubTrait
{
    use PromiseHandlingTrait;

    protected ISerializer $serializer;
    protected IDeserializer $deserializer;
    protected Client $httpClient;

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
        $options = [
            'query' => $metadata !== [] ? array_merge(...array_map(
                fn(string $key, mixed $value): array => ["metadata.{$key}" => $value],
                array_keys($metadata),
                $metadata,
            )) : [],
            'body' => $this->serializer->asJson($data),
            'headers' => [
                'Content-Type' => $contentType,
            ],
        ];
        $pubsubName = rawurlencode($pubsubName);
        $topicName = rawurlencode($topicName);
        return $this->handlePromise($this->httpClient->postAsync("/v1.0/publish/{$pubsubName}/{$topicName}", $options));
    }
}
