<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\exceptions\DaprException;
use Dapr\Helpers\JsonHelper;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

class PubSubHandler
{
    public function __construct(
        private Client $httpClient,
        private PromiseHandler $promiseHandler,
    ) {}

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
        $json = JsonHelper::encode($data);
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

    public function publishBulk(
        string $pubsubName,
        string $topicName,
        array $messages,
        array $metadata = [],
    ): void {
        $this->publishBulkAsync($pubsubName, $topicName, $messages, $metadata)->wait(true);
    }

    public function publishBulkAsync(
        string $pubsubName,
        string $topicName,
        array $messages,
        array $metadata = [],
    ): PromiseInterface {
        $pubsubName = rawurlencode($pubsubName);
        $topicName = rawurlencode($topicName);
        $options = [
            'body' => JsonHelper::encode([
                'entries' => array_map(fn(array $message): array => [
                    'event' => $message['event'] ?? $message,
                    'contentType' => $message['contentType'] ?? 'application/json',
                    'metadata' => $message['metadata'] ?? [],
                ], $messages),
            ]),
        ];
        if ($metadata !== []) {
            $options['query'] = array_merge(...array_map(
                fn(string $key, mixed $value): array => ["metadata.{$key}" => $value],
                array_keys($metadata),
                $metadata,
            ));
        }
        return $this->promiseHandler->handle($this->httpClient->postAsync(
            "/v1.0/publish/bulk/{$pubsubName}/{$topicName}",
            $options,
        ));
    }
}
