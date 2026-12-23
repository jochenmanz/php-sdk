<?php

declare(strict_types=1);

namespace Dapr\Client;

use Dapr\Consistency\Consistency;

final class DeleteTransactionRequest extends StateTransactionRequest
{
    public string $operationType {
        get => 'delete';
    }

    /** `null` when the operation is unconditional; an empty ETag counts as none. */
    public readonly ?string $etag;

    /**
     * @param string|null $etag applies the operation only while the stored value still has this ETag
     * @param array<string, string|int|float|bool> $metadata
     */
    public function __construct(
        public readonly string $key,
        ?string $etag = null,
        public readonly array $metadata = [],
        public readonly ?Consistency $consistency = null,
    ) {
        $this->etag = $etag === '' ? null : $etag;
    }

    /**
     * @return array{operation: string, request: array<string, mixed>}
     *
     * @internal the operation as the transaction API reads it
     */
    public function toArray(): array
    {
        return [
            'operation' => $this->operationType,
            'request' => [
                'key' => $this->key,
                ...self::optionalFields($this->etag, $this->metadata, $this->consistency),
            ],
        ];
    }
}
