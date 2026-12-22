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
     * The request fields after the value that Dapr only accepts when they mean something: an etag when set, metadata
     * when any, and the consistency options only next to an etag, which forces first-write.
     *
     * @param array<array-key, mixed> $metadata
     *
     * @return array<string, mixed>
     */
    protected static function optionalFields(string $etag, array $metadata, ?Consistency $consistency): array
    {
        $consistency = ($consistency ?? Consistency::EventualFirstWrite)->withFirstWrite();

        return [
            ...($etag === '' ? [] : ['etag' => $etag]),
            ...($metadata === [] ? [] : ['metadata' => \Dapr\Helpers\MetadataValue::map($metadata)]),
            ...(
                $etag === ''
                    ? []
                    : [
                        'options' => [
                            'consistency' => $consistency->consistency(),
                            'concurrency' => $consistency->concurrency(),
                        ],
                    ]
            ),
        ];
    }
}
