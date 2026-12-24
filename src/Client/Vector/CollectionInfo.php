<?php

declare(strict_types=1);

namespace Dapr\Client\Vector;

use Dapr\Client\Internal\AlphaResponse;

/**
 * @experimental an alpha API of Dapr, which may change in any version
 */
final readonly class CollectionInfo
{
    /**
     * @internal
     *
     * @param string $metric distance metric, such as `DISTANCE_METRIC_COSINE`
     * @param string $recordCount a decimal string, because the 64-bit unsigned count may not fit a PHP integer
     * @param array<string, string> $properties
     */
    public function __construct(
        public string $collection,
        public int $dimensions,
        public string $metric,
        public string $recordCount = '0',
        public array $properties = [],
    ) {}

    /**
     * @param array<array-key, mixed> $value
     *
     * @internal reads the sidecar's answer
     */
    public static function fromArray(array $value): self
    {
        return new self(
            AlphaResponse::string($value, 'collection'),
            is_int($value['dimensions'] ?? null) ? $value['dimensions'] : 0,
            AlphaResponse::string($value, 'metric'),
            AlphaResponse::count($value, 'recordCount') ?? '0',
            AlphaResponse::strings($value, 'properties'),
        );
    }
}
