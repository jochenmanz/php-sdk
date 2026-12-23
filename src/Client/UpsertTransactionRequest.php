<?php

declare(strict_types=1);

namespace Dapr\Client;

use Dapr\Consistency\Consistency;

final class UpsertTransactionRequest extends StateTransactionRequest
{
    public string $operationType {
        get => 'upsert';
    }

    public function __construct(
        public readonly string $key,
        public readonly mixed $value,
        public readonly string $etag = '',
        public readonly array $metadata = [],
        public readonly ?Consistency $consistency = null,
    ) {}

    /**
     * @return array{operation: string, request: array<string, mixed>} operation payload for the transaction API
     */
    public function toArray(): array
    {
        return [
            'operation' => $this->operationType,
            'request' => [
                'key' => $this->key,
                'value' => $this->value,
                ...self::optionalFields($this->etag, $this->metadata, $this->consistency),
            ],
        ];
    }
}
