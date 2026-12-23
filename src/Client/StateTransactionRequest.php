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
     * The request fields after the value, each left out when it is not set. An ETag forces first-write. Without one
     * there is nothing to compare, so a requested consistency is sent with last-write: some stores read first-write
     * without an ETag as "insert only".
     *
     * @param array<array-key, mixed> $metadata
     *
     * @return array<string, mixed>
     */
    protected static function optionalFields(string $etag, array $metadata, ?Consistency $consistency): array
    {
        $fields = $etag === '' ? [] : ['etag' => $etag];
        if ($metadata !== []) {
            $fields['metadata'] = \Dapr\Helpers\MetadataValue::map($metadata);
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
