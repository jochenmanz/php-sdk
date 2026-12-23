<?php

declare(strict_types=1);

namespace Dapr\Client;

use Dapr\Consistency\Consistency;

abstract class StateTransactionRequest
{
    public static function upsert(
        string $key,
        mixed $value,
        string $etag = '',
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

    public static function delete(
        string $key,
        string $etag = '',
        array $metadata = [],
        ?Consistency $consistency = null,
    ): DeleteTransactionRequest {
        return new DeleteTransactionRequest(key: $key, etag: $etag, metadata: $metadata, consistency: $consistency);
    }

    /**
     * Optional request fields omitted when unset. An ETag enforces `first-write`; without one, any requested
     * consistency is sent with `last-write` because some stores treat `first-write` without an ETag as insert-only.
     *
     * @param array<array-key, mixed> $metadata
     *
     * @return array<string, mixed>
     */
    protected static function optionalFields(string $etag, array $metadata, ?Consistency $consistency): array
    {
        $fields = $etag === '' ? [] : ['etag' => $etag];
        if ($metadata !== []) {
            $fields['metadata'] = \Dapr\Helpers\Internal\MetadataValue::map($metadata);
        }
        if ($etag !== '' || $consistency !== null) {
            $fields['options'] = [
                'consistency' => ($consistency ?? Consistency::EventualFirstWrite)->consistency(),
                'concurrency' => $etag === '' ? 'last-write' : 'first-write',
            ];
        }

        return $fields;
    }
}
