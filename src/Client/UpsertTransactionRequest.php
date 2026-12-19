<?php

declare(strict_types=1);

namespace Dapr\Client;

use Dapr\Consistency\Consistency;

/**
 * Class UpsertTransactionRequest
 * @package Dapr\Client
 */
class UpsertTransactionRequest extends StateTransactionRequest
{
    public string $operationType = 'upsert';

    public function __construct(
        public string $key,
        public mixed $value,
        public string $etag = '',
        public array $metadata = [],
        public ?Consistency $consistency = null,
    ) {}

    /**
     * @return array{operation: string, request: array<string, mixed>} The operation as the transaction API takes it
     */
    public function toArray(): array
    {
        $consistency = match ($this->consistency) {
            Consistency::StrongLastWrite, Consistency::StrongFirstWrite => Consistency::StrongFirstWrite,
            default => Consistency::EventualFirstWrite,
        };

        return [
            'operation' => $this->operationType,
            'request' => [
                'key' => $this->key,
                'value' => $this->value,
                ...self::optionalFields($this->etag, $this->metadata, $consistency),
            ],
        ];
    }
}
