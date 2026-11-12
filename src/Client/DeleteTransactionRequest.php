<?php

declare(strict_types=1);

namespace Dapr\Client;

use Dapr\Consistency\Consistency;

/**
 * Class DeleteTransactionRequest
 * @package Dapr\Client
 */
class DeleteTransactionRequest extends StateTransactionRequest
{
    public string $operationType = 'delete';

    public function __construct(
        public string $key,
        public string $etag = '',
        public array $metadata = [],
        public ?Consistency $consistency = null,
    ) {}

    /**
     * @return array{operation: string, request: array<string, mixed>} The operation as the transaction API takes it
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
