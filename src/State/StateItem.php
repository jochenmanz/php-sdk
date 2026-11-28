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

        if ($this->etag !== null) {
            $item['etag'] = $this->etag;
        }

        if ($this->etag !== null || ($this->consistency !== null
            && ($this->hasExplicitConsistency || $this->consistency !== Consistency::StrongLastWrite))) {
            $item['options'] = [
                // @mago-expect analysis:possible-method-access-on-null — Keep the nullable public property API; a caller-set null retains the existing method-call failure.
                'consistency' => $this->consistency->consistency(),
                // @mago-expect analysis:possible-method-access-on-null — Keep the nullable public property API; a caller-set null retains the existing method-call failure.
                'concurrency' => $this->consistency->concurrency(),
            ];
        }

        if ($this->metadata !== []) {
            $item['metadata'] = $this->metadata;
        }

        return $item;
    }
}
