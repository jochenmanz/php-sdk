<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\BulkPublishFailedEntry;
use Dapr\Client\BulkPublishResponse;
use Dapr\Helpers\JsonHelper;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

// @mago-expect lint:cyclomatic-complexity — pubsub building block covers publish, publishBulk, and error-recovery logic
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
            'query' => $metadata !== []
                ? array_merge(...array_map(
                    static fn(string $key, mixed $value): array => ["metadata.{$key}" => $value],
                    array_keys($metadata),
                    $metadata,
                ))
                : [],
            'body' => $json,
            'headers' => [
                'Content-Type' => $contentType,
            ],
        ];
        $pubsubName = rawurlencode($pubsubName);
        $topicName = rawurlencode($topicName);
        return $this->promiseHandler->handle($this->httpClient->postAsync(
            "/v1.0/publish/{$pubsubName}/{$topicName}",
            $options,
        ));
    }

    public function publishBulk(
        string $pubsubName,
        string $topicName,
        array $messages,
        array $metadata = [],
    ): BulkPublishResponse {
        return $this->publishBulkAsync($pubsubName, $topicName, $messages, $metadata)->wait(true);
    }

    public function publishBulkAsync(
        string $pubsubName,
        string $topicName,
        array $messages,
        array $metadata = [],
    ): PromiseInterface {
        $pubsubName = rawurlencode($pubsubName);
        $topicName = rawurlencode($topicName);
        $entries = array_map(static fn(array $message): array => [
            'entryId' => $message['entryId'] ?? bin2hex(random_bytes(16)),
            'event' => $message['event'] ?? $message,
            'contentType' => $message['contentType'] ?? 'application/json',
            'metadata' => $message['metadata'] ?? (object) [],
        ], $messages);
        $options = [
            'body' => JsonHelper::encode($entries),
        ];
        if ($metadata !== []) {
            $options['query'] = array_merge(...array_map(
                static fn(string $key, mixed $value): array => ["metadata.{$key}" => $value],
                array_keys($metadata),
                $metadata,
            ));
        }
        return $this->promiseHandler->handle(
            $this->httpClient->postAsync("/v1.0/publish/bulk/{$pubsubName}/{$topicName}", $options),
            fn(ResponseInterface $response): BulkPublishResponse => $this->parseBulkResponse($response, $entries),
            fn(\Throwable $exception): BulkPublishResponse => $this->parseBulkError($exception, $entries),
        );
    }

    private function parseBulkResponse(ResponseInterface $response, array $entries): BulkPublishResponse
    {
        $statusCode = $response->getStatusCode();
        if ($statusCode === 204) {
            return new BulkPublishResponse();
        }
        $body = $response->getBody()->getContents();
        $data = JsonHelper::decode($body);
        $failed = [];
        foreach ($data['failedEntries'] ?? [] as $failedEntry) {
            $entryId = $failedEntry['entryId'] ?? '';
            $original = [];
            foreach ($entries as $entry) {
                if (($entry['entryId'] ?? '') !== $entryId) {
                    continue;
                }

                $original = $entry;
                break;
            }
            $failed[] = new BulkPublishFailedEntry(
                entryId: $entryId,
                error: $failedEntry['error'] ?? 'Unknown error',
                originalMessage: $original,
            );
        }
        return new BulkPublishResponse($failed);
    }

    private function parseBulkError(\Throwable $exception, array $entries): BulkPublishResponse
    {
        $body = $this->extractErrorBody($exception);

        try {
            $data = JsonHelper::decode($body);
            $failedMessages = $data['failedEntries'] ?? null;
            if ($failedMessages !== null) {
                $failed = [];
                foreach ($failedMessages as $failedEntry) {
                    $failed[] = new BulkPublishFailedEntry(
                        entryId: $failedEntry['entryId'] ?? '',
                        error: $failedEntry['error'] ?? 'Unknown error',
                    );
                }
                return new BulkPublishResponse($failed);
            }
        } catch (\Throwable) { // @mago-expect lint:no-empty-catch-clause — non-JSON body; fall through to treat all entries as failed
        }

        return new BulkPublishResponse(array_map(
            static fn(array $entry): BulkPublishFailedEntry => new BulkPublishFailedEntry(
                entryId: $entry['entryId'] ?? '',
                error: $body ?: $exception->getMessage(),
                originalMessage: $entry,
            ),
            $entries,
        ));
    }

    private function extractErrorBody(\Throwable $exception): string
    {
        if (!$exception instanceof BadResponseException) {
            return $exception->getMessage();
        }
        $response = $exception->getResponse();

        return $response->getBody()->getContents();
    }
}
