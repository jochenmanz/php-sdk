<?php

declare(strict_types=1);

namespace Dapr\Client\Vector;

use Dapr\Client\Internal\AlphaResponse;

/**
 * @experimental an alpha API of Dapr, which may change in any version
 */
final readonly class VectorRecord implements \JsonSerializable
{
    /**
     * @param list<float|int> $values
     * @param string|null $payload raw bytes; the SDK encodes them as base64
     * @param array<array-key, mixed>|null $metadata
     */
    public function __construct(
        public string $id,
        public array $values = [],
        public ?string $payload = null,
        public ?array $metadata = null,
    ) {}

    /**
     * @param array<array-key, mixed> $value
     *
     * @internal reads the sidecar's answer
     */
    public static function fromArray(array $value): self
    {
        return new self(
            AlphaResponse::string($value, 'id'),
            AlphaResponse::numbers($value, 'values'),
            AlphaResponse::bytes($value, 'payload'),
            AlphaResponse::optionalObject($value, 'metadata'),
        );
    }

    /**
     * @return array{id: string, values: list<float|int>, payload?: string, metadata?: object}
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        $value = ['id' => $this->id, 'values' => $this->values];
        if ($this->payload !== null) {
            $value['payload'] = base64_encode($this->payload);
        }
        if ($this->metadata !== null) {
            $value['metadata'] = (object) $this->metadata;
        }
        return $value;
    }
}
