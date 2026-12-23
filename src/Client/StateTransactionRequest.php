<?php

declare(strict_types=1);

namespace Dapr\Client;

use Dapr\Consistency\Consistency;
use Dapr\Helpers\Internal\MetadataValue;

/**
 * One operation of {@see \Dapr\Client\Handlers\StateHandler::transaction()}.
 */
abstract class StateTransactionRequest
{
    /**
     * @param array<string, string|int|float|bool> $metadata
     */
    public static function upsert(
        string $key,
        mixed $value,
        ?string $etag = null,
        array $metadata = [],
        ?Consistency $consistency = null,
    ): UpsertTransactionRequest {
        return new UpsertTransactionRequest(
            key: $key,
            value: $value,
            etag: $etag,
            metadata: $metadata,
            consistency: $consistency,
        );
    }

    /**
     * @param array<string, string|int|float|bool> $metadata
     */
    public static function delete(
        string $key,
        ?string $etag = null,
        array $metadata = [],
        ?Consistency $consistency = null,
    ): DeleteTransactionRequest {
        return new DeleteTransactionRequest(key: $key, etag: $etag, metadata: $metadata, consistency: $consistency);
    }

    /**
     * The event that Dapr's outbox publishes once the transaction has written `$key`. Add an upsert of the same key to the
     * transaction. The store needs the metadata `outboxPublishPubsub` and `outboxPublishTopic`; without them, `$data` is
     * stored under the key instead.
     *
     * @param mixed $data JSON-encodable
     */
    public static function outboxEvent(string $key, mixed $data): UpsertTransactionRequest
    {
        return new UpsertTransactionRequest(
            key: $key,
            value: $data,
            // Without the content type, Dapr publishes its own text form of the data instead of JSON.
            metadata: ['outbox.projection' => 'true', 'contentType' => 'application/json'],
        );
    }

    /**
     * Optional request fields omitted when unset. An ETag enforces `first-write`; without one, any requested
     * consistency is sent with `last-write` because some stores treat `first-write` without an ETag as insert-only.
     *
     * @param array<string, string|int|float|bool> $metadata
     *
     * @return array<string, mixed>
     */
    protected static function optionalFields(?string $etag, array $metadata, ?Consistency $consistency): array
    {
        $fields = $etag === null ? [] : ['etag' => $etag];
        if ($metadata !== []) {
            $fields['metadata'] = MetadataValue::map($metadata);
        }
        if ($etag !== null || $consistency !== null) {
            $fields['options'] = [
                'consistency' => ($consistency ?? Consistency::EventualFirstWrite)->consistency(),
                'concurrency' => $etag === null ? 'last-write' : 'first-write',
            ];
        }

        return $fields;
    }
}
