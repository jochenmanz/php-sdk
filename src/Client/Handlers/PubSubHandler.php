<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\BulkPublishFailedEntry;
use Dapr\Client\BulkPublishResponse;
use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Internal\ResponseJson;
use Dapr\Client\Internal\Transport\SidecarTransport;
use Dapr\Concurrency\Internal\Await;
use Dapr\Exceptions\DaprException;
use Dapr\Helpers\Internal\JsonHelper;
use Dapr\Helpers\Internal\MetadataQuery;
use Dapr\Helpers\Internal\MetadataValue;
use Dapr\PubSub\CloudEvent;
use Psr\Http\Message\ResponseInterface;

// @mago-expect lint:cyclomatic-complexity — reads failed entries from both success and error responses
final class PubSubHandler
{
    // Dapr wraps any other content type into a CloudEvent of its own.
    private const string CLOUD_EVENT = 'application/cloudevents+json';

    /**
     * @internal use the property of {@see \Dapr\Client\DaprClient}
     */
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    /**
     * Publishes one event. A string with a non-JSON `$contentType` is sent as is; everything else is JSON-encoded.
     *
     * @param array<string, string|int|float|bool> $metadata
     * @param string $contentType ignored for a {@see CloudEvent}, which is always sent as `application/cloudevents+json`
     *
     * @throws DaprException when the sidecar rejects the event or cannot be reached
     */
    public function publish(
        string $pubsubName,
        string $topicName,
        mixed $data,
        array $metadata = [],
        string $contentType = 'application/json',
    ): void {
        if ($data instanceof CloudEvent) {
            $contentType = self::CLOUD_EVENT;
        }
        // Treat strings with non-JSON content types as raw payloads (text or binary).
        $raw = is_string($data) && !str_contains(strtolower($contentType), 'json');
        $pubsubName = PathSegment::encode($pubsubName, 'pubsubName');
        $topicName = PathSegment::encode($topicName, 'topicName');
        Await::response($this->transport, 'POST', "/v1.0/publish/{$pubsubName}/{$topicName}", [
            'query' => MetadataQuery::from($metadata),
            'body' => $raw ? $data : JsonHelper::encode($data),
            'headers' => ['Content-Type' => $contentType],
        ]);
    }

    /**
     * Publishes multiple messages in one call. Each entry is either a raw event payload or an explicit envelope
     * `['event' => ..., 'entryId' => ..., 'contentType' => ..., 'metadata' => ...]`. Because an array containing only
     * `event` and optional `entryId`/`contentType`/`metadata` keys is always parsed as an envelope, wrap payloads
     * matching that shape inside an outer envelope. The content type defaults to `application/cloudevents+json` for a
     * {@see CloudEvent}, and to `application/json` for everything else.
     *
     * Entries reported as failed by the sidecar are returned in the result alongside their original messages, even on
     * HTTP error responses. Failures without a usable per-entry report (unreachable sidecar, non-JSON or malformed
     * error body) throw {@see DaprException}.
     *
     * @param array<array-key, array<array-key, mixed>|CloudEvent> $messages
     * @param array<string, string|int|float|bool> $metadata
     *
     * @throws DaprException when the request fails without reporting failed entries
     */
    public function publishBulk(
        string $pubsubName,
        string $topicName,
        array $messages,
        array $metadata = [],
    ): BulkPublishResponse {
        $pubsubName = PathSegment::encode($pubsubName, 'pubsubName');
        $topicName = PathSegment::encode($topicName, 'topicName');
        /** @var array<array-key, array{entryId: string, event: mixed, contentType: mixed, metadata: mixed}> $entries */
        // Re-index to guarantee a JSON array even when the caller passes sparse or associative keys.
        $entries = array_values(array_map(
            static function (array|CloudEvent $message): array {
                $envelope =
                    is_array($message)
                    && array_key_exists('event', $message)
                    && array_diff_key($message, [
                        'event' => true,
                        'entryId' => true,
                        'contentType' => true,
                        'metadata' => true,
                    ]) === [];
                $options = $envelope ? $message : [];
                // The `originalMessage` of a failed entry, passed back here for a retry, holds its metadata as an object.
                // @mago-expect analysis:mixed-assignment — narrowed below
                $metadata = $options['metadata'] ?? null;
                // @mago-expect analysis:mixed-assignment — payloads may have any JSON-encodable type
                $event = $envelope ? $message['event'] : $message;

                return [
                    'entryId' => $options['entryId'] ?? bin2hex(random_bytes(16)),
                    'event' => $event,
                    'contentType' =>
                        $options['contentType']
                            ?? ($event instanceof CloudEvent ? self::CLOUD_EVENT : 'application/json'),
                    // Sidecar expects metadata as a string map; object cast ensures empty maps encode as `{}`.
                    'metadata' => MetadataValue::map(
                        is_array($metadata) || $metadata instanceof \stdClass ? (array) $metadata : [],
                    ),
                ];
            },
            $messages,
        ));
        try {
            $response = Await::response($this->transport, 'POST', "/v1.0/publish/bulk/{$pubsubName}/{$topicName}", [
                'body' => JsonHelper::encode($entries),
                'query' => MetadataQuery::from($metadata),
            ]);
        } catch (DaprException $failure) {
            // The sidecar may answer with an error status and still report which entries failed; return those as data.
            $failedEntries = self::reportedFailures($failure) ?? throw $failure;

            return new BulkPublishResponse(self::matchFailedEntries($failedEntries, $entries));
        }

        return new BulkPublishResponse(self::matchFailedEntries(self::failedEntries($response), $entries));
    }

    /**
     * @return list<array{entryId?: string, error?: string}>
     */
    private static function failedEntries(ResponseInterface $response): array
    {
        if ($response->getStatusCode() === 204) {
            return [];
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
        /** @var array{failedEntries?: list<array{entryId?: string, error?: string}>|null} $data */

        return $data['failedEntries'] ?? [];
    }

    /**
     * @return list<array{entryId?: string, error?: string}>|null per-entry report from the error body, or `null` if
     *                                                              missing, empty, or lacking an entry ID
     */
    private static function reportedFailures(DaprException $failure): ?array
    {
        try {
            // @mago-expect analysis:mixed-assignment — decoded JSON from an error body; checked below
            $data = JsonHelper::decode($failure->getResponseBody() ?? $failure->getMessage());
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
    private static function matchFailedEntries(array $failedEntries, array $entries): array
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
}
