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
        $values = array_values(array_map(
            static fn(mixed $entry): float|int => is_int($entry) || is_float($entry)
                ? $entry
                : throw new \Dapr\Exceptions\MalformedResponse('Vector values must be numbers.'),
            AlphaResponse::object($value, 'values'),
        ));
        return new self(
            AlphaResponse::string($value, 'id'),
            $values,
            is_string($value['payload'] ?? null) ? AlphaResponse::bytes($value['payload']) : null,
            is_array($value['metadata'] ?? null) ? $value['metadata'] : null,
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
