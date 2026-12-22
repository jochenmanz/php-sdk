<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\BulkPublishFailedEntry;
use Dapr\Client\BulkPublishResponse;
use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\Internal\ResponseJson;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Concurrency\Await;
use Dapr\Exceptions\DaprException;
use Dapr\Helpers\JsonHelper;
use Dapr\Helpers\MetadataQuery;
use Dapr\Helpers\MetadataValue;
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
        Await::on($this->publishRequest($pubsubName, $topicName, $data, $metadata, $contentType), $this->transport);
    }

    /**
     * @return PromiseInterface<\Psr\Http\Message\ResponseInterface>
     */
    private function publishRequest(
        string $pubsubName,
        string $topicName,
        mixed $data,
        array $metadata = [],
        string $contentType = 'application/json',
    ): PromiseInterface {
        // A string for a content type other than JSON is the payload itself (text or binary), sent as is
        $raw = is_string($data) && !str_contains(strtolower($contentType), 'json');
        $options = [
            'query' => MetadataQuery::from($metadata),
            'body' => $raw ? $data : JsonHelper::encode($data),
            'headers' => [
                'Content-Type' => $contentType,
            ],
        ];
        $pubsubName = PathSegment::encode($pubsubName, 'pubsubName');
        $topicName = PathSegment::encode($topicName, 'topicName');
        return PromiseHandler::handle($this->transport->request(
            'POST',
            "/v1.0/publish/{$pubsubName}/{$topicName}",
            $options,
        ));
    }

    /**
     * Publishes several messages in one call. A message is an event as is, or an envelope
     * `['event' => ..., 'entryId' => ..., 'contentType' => ..., 'metadata' => ...]`. The two cannot always be told
     * apart: an array with an `event` key and no other keys than `entryId`, `contentType` and `metadata` is always read
     * as an envelope, so wrap such a payload in an envelope of its own.
     *
     * Entries the sidecar reports as failed come back in the result, with the original message, even when the call
     * itself failed. A failure with no per-entry report (an unreachable sidecar, a non-JSON or malformed error body) is
     * thrown as a {@see DaprException}, like a failed single publish.
     *
     * @throws DaprException when the whole request failed without naming the failed entries
     */
    public function publishBulk(
        string $pubsubName,
        string $topicName,
        array $messages,
        array $metadata = [],
    ): BulkPublishResponse {
        return Await::on($this->publishBulkRequest($pubsubName, $topicName, $messages, $metadata), $this->transport);
    }

    /**
     * @return PromiseInterface<\Dapr\Client\BulkPublishResponse>
     */
    private function publishBulkRequest(
        string $pubsubName,
        string $topicName,
        array $messages,
        array $metadata = [],
    ): PromiseInterface {
        $pubsubName = PathSegment::encode($pubsubName, 'pubsubName');
        $topicName = PathSegment::encode($topicName, 'topicName');
        /** @var array<array-key, array{entryId: string, event: mixed, contentType: mixed, metadata: mixed}> $entries */
        // A list for the sidecar whatever the caller's keys: a sparse or keyed array would encode as a JSON object
        $entries = array_values(array_map(
            static function (array $message): array {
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
                    // The sidecar reads metadata as a string map: an empty one is `{}`, never `[]`
                    'metadata' => MetadataValue::map(
                        is_array($options['metadata'] ?? null) ? $options['metadata'] : [],
                    ),
                ];
            },
            $messages,
        ));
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
        $data = ResponseJson::decode(
            $response,
            'a JSON object with a list of failed entries',
            static fn(array $data): bool => (
                (!array_is_list($data) || $data === [])
                && ResponseJson::listOfRecords(
                    $data,
                    'failedEntries',
                    [],
                    [
                        'entryId' => ['string'],
                        'error' => ['string'],
                    ],
                )
            ),
        );
        /** @var array{failedEntries?: list<array{entryId?: string, error?: string}>} $data */

        return new BulkPublishResponse($this->matchFailedEntries($data['failedEntries'] ?? [], $entries));
    }

    /**
     * The sidecar may fail a bulk publish and still report which entries failed: those failures stay data. Without a
     * usable per-entry report the whole request failed, and the failure is thrown like a single publish's.
     *
     * @param array<array-key, array{entryId: string, event: mixed, contentType: mixed, metadata: mixed}> $entries
     *
     * @throws \Throwable the failure itself when it names no failed entries
     */
    private function parseBulkError(\Throwable $exception, array $entries): BulkPublishResponse
    {
        $failedEntries = $this->reportedFailures($exception);
        if ($failedEntries === null) {
            throw $exception;
        }

        return new BulkPublishResponse($this->matchFailedEntries($failedEntries, $entries));
    }

    /**
     * @return list<array{entryId?: string, error?: string}>|null the per-entry report of an error body, or null when
     *                                                              there is none, it is empty, or an entry names no ID
     */
    private function reportedFailures(\Throwable $exception): ?array
    {
        try {
            // @mago-expect analysis:mixed-assignment — decoded JSON from an error body; checked below
            $data = JsonHelper::decode($this->extractErrorBody($exception));
        } catch (\JsonException) {
            return null;
        }
        // @mago-expect analysis:mixed-assignment — decoded JSON from an error body; checked below
        $failedEntries = is_array($data) ? $data['failedEntries'] ?? null : null;
        // An empty list or an entry without an ID names nothing to retry: it must not turn the HTTP error into success
        if (
            !is_array($failedEntries)
            || $failedEntries === []
            || !array_all(
                $failedEntries,
                static fn(mixed $entry): bool => (
                    is_array($entry)
                    && is_string($entry['entryId'] ?? null)
                    && $entry['entryId'] !== ''
                    && is_string($entry['error'] ?? '')
                ),
            )
        ) {
            return null;
        }

        /** @var list<array{entryId?: string, error?: string}> $failedEntries */
        return array_values($failedEntries);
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
