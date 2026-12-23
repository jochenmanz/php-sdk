<?php

declare(strict_types=1);

namespace Dapr\State;

use Dapr\Consistency\Consistency;
use Dapr\Helpers\Internal\MetadataValue;

/**
 * @template-covariant T = mixed
 */
final readonly class StateItem implements \JsonSerializable
{
    /**
     * @param T $value
     * @param ?Consistency $consistency `null` for the default of the store
     * @param string|null $etag saves the item only while the stored value still has this ETag
     * @param array<string, string|int|float|bool> $metadata
     */
    public function __construct(
        public string $key,
        public mixed $value,
        public ?Consistency $consistency = null,
        public ?string $etag = null,
        public array $metadata = [],
    ) {}

    /**
     * The same item with a new value. It keeps the ETag, so saving it fails if someone else has changed the state.
     *
     * @template U
     *
     * @param U $value
     *
     * @return self<U>
     */
    public function withValue(mixed $value): self
    {
        return new self($this->key, $value, $this->consistency, $this->etag, $this->metadata);
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        $item = [
            'key' => $this->key,
            'value' => $this->value,
        ];
        $consistency = $this->consistency;
        if (($this->etag ?? '') !== '') {
            $item['etag'] = $this->etag;
            // Stores ignore the ETag of a last-write request
            $consistency = ($consistency ?? Consistency::StrongFirstWrite)->withFirstWrite();
        }
        if ($consistency !== null) {
            $item['options'] = [
                'consistency' => $consistency->consistency(),
                'concurrency' => $consistency->concurrency(),
            ];
        }
        if ($this->metadata !== []) {
            $item['metadata'] = MetadataValue::map($this->metadata);
        }

        return $item;
    }
}
