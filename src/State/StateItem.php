<?php

declare(strict_types=1);

namespace Dapr\State;

use Dapr\Consistency\Consistency;
use Dapr\Consistency\StrongLastWrite;

class StateItem implements \JsonSerializable
{
    public function __construct(
        public string $key,
        public mixed $value,
        public Consistency|null $consistency = null,
        public string|null $etag = null,
        public array $metadata = [],
    ) {
        if ($this->consistency === null) {
            $this->consistency = StrongLastWrite::instance();
        }
    }

    public function jsonSerialize(): array
    {
        $item = [
            'key' => $this->key,
            'value' => $this->value,
        ];

        if ($this->etag !== null) {
            $item['etag'] = $this->etag;
            $item['options'] = [
                'consistency' => $this->consistency->getConsistency(),
                'concurrency' => $this->consistency->getConcurrency(),
            ];
        }

        if ($this->metadata !== []) {
            $item['metadata'] = $this->metadata;
        }

        return $item;
    }
}
