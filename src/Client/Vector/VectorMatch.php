<?php

declare(strict_types=1);

namespace Dapr\Client\Vector;

use Dapr\Client\Internal\AlphaResponse;

/**
 * @experimental an alpha API of Dapr, which may change in any version
 */
final readonly class VectorMatch
{
    /** @internal */
    public function __construct(
        public VectorRecord $record,
        public float $score,
    ) {}

    /**
     * @param array<array-key, mixed> $value
     *
     * @internal reads the sidecar's answer
     */
    public static function fromArray(array $value): self
    {
        return new self(
            VectorRecord::fromArray(AlphaResponse::object($value, 'record')),
            AlphaResponse::number($value, 'score'),
        );
    }
}
