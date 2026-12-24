<?php

declare(strict_types=1);

namespace Dapr\Client;

use Dapr\Consistency\Consistency;
use Dapr\Helpers\Internal\MetadataValue;

/**
 * One operation of {@see \Dapr\Client\Handlers\StateHandler::transaction()}.
 */
final readonly class StateTransactionRequest
{
    // @mago-expect lint:excessive-parameter-list — the fields of one operation
    /**
     * @param 'upsert'|'delete' $operation
     * @param array<string, string|int|float|bool> $metadata
     */
    private function __construct(
        /** @internal */
        public string $operation,
        /** @internal */
        public string $key,
        private mixed $value,
        /** @internal */
        public ?string $etag,
        /** @internal */
        public array $metadata,
        private ?Consistency $consistency,
    ) {}

    /**
     * @param string|null $etag applies the operation only while the stored value still has this ETag
     * @param array<string, string|int|float|bool> $metadata
     */
    public static function upsert(
        string $key,
        mixed $value,
        ?Consistency $consistency = null,
        ?string $etag = null,
        array $metadata = [],
    ): self {
        return new self('upsert', $key, $value, $etag === '' ? null : $etag, $metadata, $consistency);
    }

    /**
     * @param string|null $etag applies the operation only while the stored value still has this ETag
     * @param array<string, string|int|float|bool> $metadata
     */
    public static function delete(
        string $key,
        ?Consistency $consistency = null,
        ?string $etag = null,
        array $metadata = [],
    ): self {
        return new self('delete', $key, null, $etag === '' ? null : $etag, $metadata, $consistency);
    }

    /**
     * The event that Dapr's outbox publishes once the transaction has written `$key`, instead of the stored value. The
     * transaction needs an upsert of the same key. The store needs the metadata `outboxPublishPubsub` and
     * `outboxPublishTopic`; without them, Dapr publishes nothing and reports no error.
     *
     * @param mixed $data JSON-encodable
     */
    public static function outboxEvent(string $key, mixed $data): self
    {
        // Without the content type, Dapr publishes its own text form of the data instead of JSON.
        return self::upsert($key, $data, metadata: [
            'outbox.projection' => 'true',
            'contentType' => 'application/json',
        ]);
    }

    /**
     * An ETag enforces `first-write`; without one, any requested consistency is sent with `last-write` because some
     * stores treat `first-write` without an ETag as insert-only.
     *
     * @return array{operation: string, request: array<string, mixed>}
     *
     * @internal the operation as the transaction API reads it
     */
    public function toArray(): array
    {
        $request = ['key' => $this->key];
        if ($this->operation === 'upsert') {
            $request['value'] = $this->value;
        }
        if ($this->etag !== null) {
            $request['etag'] = $this->etag;
        }
        if ($this->metadata !== []) {
            $request['metadata'] = MetadataValue::map($this->metadata);
        }
        if ($this->etag !== null || $this->consistency !== null) {
            $request['options'] = [
                'consistency' => ($this->consistency ?? Consistency::EventualFirstWrite)->consistency(),
                'concurrency' => $this->etag === null ? 'last-write' : 'first-write',
            ];
        }

        return ['operation' => $this->operation, 'request' => $request];
    }
}
