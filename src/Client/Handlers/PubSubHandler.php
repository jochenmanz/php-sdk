<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\BulkPublishFailedEntry;
use Dapr\Client\BulkPublishResponse;
use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\Internal\ResponseJson;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Concurrency\Internal\Await;
use Dapr\Exceptions\DaprException;
use Dapr\Helpers\Internal\JsonHelper;
use Dapr\Helpers\Internal\MetadataQuery;
use Dapr\Helpers\Internal\MetadataValue;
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
        // Treat strings with non-JSON content types as raw payloads (text or binary).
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
     * Publishes multiple messages in one call. Each entry is either a raw event payload or an explicit envelope
     * `['event' => ..., 'entryId' => ..., 'contentType' => ..., 'metadata' => ...]`. Because an array containing only
     * `event` and optional `entryId`/`contentType`/`metadata` keys is always parsed as an envelope, wrap payloads
     * matching that shape inside an outer envelope.
     *
     * Entries reported as failed by the sidecar are returned in the result alongside their original messages, even on
     * HTTP error responses. Failures without a usable per-entry report (unreachable sidecar, non-JSON or malformed
     * error body) throw {@see DaprException}.
     *
     * @throws DaprException when the request fails without reporting failed entries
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
        // Re-index to guarantee a JSON array even when the caller passes sparse or associative keys.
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
                    // Sidecar expects metadata as a string map; object cast ensures empty maps encode as `{}`.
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
     * Sidecar may return an HTTP error status that still includes per-entry failure details; preserve those as data.
     * Without a usable per-entry report, rethrow the original exception.
     *
     * @param array<array-key, array{entryId: string, event: mixed, contentType: mixed, metadata: mixed}> $entries
     *
     * @throws \Throwable original exception when no per-entry failure report is present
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
     * @return list<array{entryId?: string, error?: string}>|null per-entry report from the error body, or `null` if
     *                                                              missing, empty, or lacking an entry ID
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
        // An empty list or missing entryId gives nothing to retry; do not downgrade the HTTP error to success.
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
     * Matches each reported failure back to its original outgoing entry by `entryId` so callers can retry it.
     * Unrecognized IDs retain an empty `originalMessage`.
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
