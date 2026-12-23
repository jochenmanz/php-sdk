<?php

declare(strict_types=1);

namespace Dapr\State;

use Dapr\Consistency\Consistency;

final readonly class StateItem implements \JsonSerializable
{
    public Consistency $consistency;

    private bool $hasExplicitConsistency;

    /**
     * @param ?Consistency $consistency the default of the store when omitted
     * @param array<array-key, mixed> $metadata
     */
    public function __construct(
        public string $key,
        public mixed $value,
        ?Consistency $consistency = null,
        public ?string $etag = null,
        public array $metadata = [],
    ) {
        $this->hasExplicitConsistency = $consistency !== null;
        $this->consistency = $consistency ?? Consistency::StrongLastWrite;
    }

    public function jsonSerialize(): array
    {
        $item = [
            'key' => $this->key,
            'value' => $this->value,
        ];

        $hasEtag = ($this->etag ?? '') !== '';
        if ($hasEtag) {
            $item['etag'] = $this->etag;
        }

        if ($hasEtag || $this->hasExplicitConsistency) {
            $consistency = $hasEtag ? $this->consistency->withFirstWrite() : $this->consistency;
            $item['options'] = [
                'consistency' => $consistency->consistency(),
                'concurrency' => $consistency->concurrency(),
            ];
        }

        if ($this->metadata !== []) {
            $item['metadata'] = \Dapr\Helpers\Internal\MetadataValue::map($this->metadata);
        }

        return $item;
    }
}
