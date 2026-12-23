<?php

declare(strict_types=1);

namespace Dapr\State;

use Dapr\Consistency\Consistency;

class StateItem implements \JsonSerializable
{
    private bool $hasExplicitConsistency = false;

    public function __construct(
        public string $key,
        public mixed $value,
        public ?Consistency $consistency = null,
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

        if (
            $hasEtag
            || $this->consistency !== null
            && ($this->hasExplicitConsistency || $this->consistency !== Consistency::StrongLastWrite)
        ) {
            $consistency = $this->consistency ?? Consistency::StrongLastWrite;
            $consistency = $hasEtag ? $consistency->withFirstWrite() : $consistency;
            $item['options'] = [
                'consistency' => $consistency->consistency(),
                'concurrency' => $consistency->concurrency(),
            ];
        }

        if ($this->metadata !== []) {
            $item['metadata'] = \Dapr\Helpers\MetadataValue::map($this->metadata);
        }

        return $item;
    }
}
