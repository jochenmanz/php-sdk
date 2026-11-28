<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\BulkPublishFailedEntry;
use Dapr\Client\BulkPublishResponse;
use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Exceptions\DaprException;
use Dapr\Helpers\JsonHelper;
use Dapr\Helpers\MetadataQuery;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

// @mago-expect lint:cyclomatic-complexity — pubsub building block covers publish, publishBulk, and error-recovery logic
class PubSubHandler
{
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    public function publish(
        string $pubsubName,
        string $topicName,
        mixed $data,
        array $metadata = [],
        string $contentType = 'application/json',
    ): void {
        $this->publishAsync($pubsubName, $topicName, $data, $metadata, $contentType)->wait(true);
    }

    /**
     * @return PromiseInterface<\Psr\Http\Message\ResponseInterface>
     */
    public function publishAsync(
        string $pubsubName,
        string $topicName,
        mixed $data,
        array $metadata = [],
        string $contentType = 'application/json',
    ): PromiseInterface {
        $json = JsonHelper::encode($data);
        $options = [
            'query' => MetadataQuery::from($metadata),
            'body' => $json,
            'headers' => [
                'Content-Type' => $contentType,
            ],
        ];
        $pubsubName = rawurlencode($pubsubName);
        $topicName = rawurlencode($topicName);
        return PromiseHandler::handle($this->transport->request(
            'POST',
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
        // @mago-expect lint:inline-variable-return — Guzzle promises expose wait() as mixed
        $response = $this->publishBulkAsync($pubsubName, $topicName, $messages, $metadata)->wait(true);

        return $response;
    }

    /**
     * @return PromiseInterface<\Dapr\Client\BulkPublishResponse>
     */
    public function publishBulkAsync(
        string $pubsubName,
        string $topicName,
        array $messages,
        array $metadata = [],
    ): PromiseInterface {
        $pubsubName = rawurlencode($pubsubName);
        $topicName = rawurlencode($topicName);
        /** @var array<array-key, array{entryId: string, event: mixed, contentType: mixed, metadata: mixed}> $entries */
        $entries = array_map(static function (array $message): array {
            $envelope =
                array_key_exists('event', $message)
                && array_diff_key($message, [
                    'event' => true,
                    'entryId' => true,
                    'contentType' => true,
                    'metadata' => true,
                ]) === [];
            $options = $envelope ? $message : [];

            return [
                'entryId' => $options['entryId'] ?? bin2hex(random_bytes(16)),
                'event' => $envelope ? $message['event'] : $message,
                'contentType' => $options['contentType'] ?? 'application/json',
                'metadata' => $options['metadata'] ?? (object) [],
            ];
        }, $messages);
        $options = [
            'body' => JsonHelper::encode($entries),
            'query' => MetadataQuery::from($metadata),
        ];
        return PromiseHandler::handle(
            $this->transport->request('POST', "/v1.0/publish/bulk/{$pubsubName}/{$topicName}", $options),
            fn(ResponseInterface $response): BulkPublishResponse => $this->parseBulkResponse($response, $entries),
            fn(\Throwable $exception): BulkPublishResponse => $this->parseBulkError($exception, $entries),
        );
    }

    /**
     * @param array<array-key, array{entryId: string, event: mixed, contentType: mixed, metadata: mixed}> $entries
     */
    private function parseBulkResponse(ResponseInterface $response, array $entries): BulkPublishResponse
    {
        if ($response->getStatusCode() === 204) {
            return new BulkPublishResponse();
        }
        /** @var array{failedEntries?: list<array{entryId?: string, error?: string}>} $data */
        $data = JsonHelper::decode($response->getBody()->getContents());

        return new BulkPublishResponse($this->matchFailedEntries($data['failedEntries'] ?? [], $entries));
    }

    /**
     * @param array<array-key, array{entryId: string, event: mixed, contentType: mixed, metadata: mixed}> $entries
     */
    private function parseBulkError(\Throwable $exception, array $entries): BulkPublishResponse
    {
        $body = $this->extractErrorBody($exception);

        try {
            /** @var array{failedEntries?: list<array{entryId?: string, error?: string}>}|null $data */
            $data = JsonHelper::decode($body);
            $failedEntries = $data['failedEntries'] ?? null;
            if ($failedEntries !== null) {
                return new BulkPublishResponse($this->matchFailedEntries($failedEntries, $entries));
            }
        } catch (\Throwable) { // @mago-expect lint:no-empty-catch-clause — malformed reports use the all-entry fallback below
            // A malformed error report cannot identify individual failures; retain every original entry below.
        }

        // No per-entry report: the whole request failed, so every entry may be retried.
        return new BulkPublishResponse(array_map(
            static fn(array $entry): BulkPublishFailedEntry => new BulkPublishFailedEntry(
                entryId: $entry['entryId'],
                error: $body ?: $exception->getMessage(),
                originalMessage: $entry,
            ),
            $entries,
        ));
    }

    /**
     * Pairs each failure the sidecar reports with the entry it sent, by entry id, so the caller can retry it.
     * A failure for an id that was not sent keeps an empty original message.
     *
     * @param list<array{entryId?: string, error?: string}> $failedEntries
     * @param array<array-key, array{entryId: string, event: mixed, contentType: mixed, metadata: mixed}> $entries
     * @return list<BulkPublishFailedEntry>
     */
    private function matchFailedEntries(array $failedEntries, array $entries): array
    {
        $sentById = [];
        foreach ($entries as $entry) {
            $sentById[$entry['entryId']] ??= $entry;
        }

        return array_map(
            static fn(array $failedEntry): BulkPublishFailedEntry => new BulkPublishFailedEntry(
                entryId: $failedEntry['entryId'] ?? '',
                error: $failedEntry['error'] ?? 'Unknown error',
                originalMessage: $sentById[$failedEntry['entryId'] ?? ''] ?? [],
            ),
            $failedEntries,
        );
    }

    private function extractErrorBody(\Throwable $exception): string
    {
        return $exception instanceof DaprException
            ? $exception->getResponseBody() ?? $exception->getMessage()
            : $exception->getMessage();
    }
}
