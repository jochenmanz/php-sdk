<?php

declare(strict_types=1);

namespace Dapr\Client\Vector;

use Dapr\Client\Internal\AlphaResponse;

/**
 * @experimental an alpha API of Dapr, which may change in any version
 */
final readonly class VectorQueryResult
{
    /**
     * @internal
     *
     * @param list<VectorMatch> $matches
     */
    public function __construct(
        public array $matches,
        public string $metric,
    ) {}

    /**
     * @param array<array-key, mixed> $value
     *
     * @internal reads the sidecar's answer
     */
    public static function fromArray(array $value): self
    {
        return new self(
            array_map(VectorMatch::fromArray(...), AlphaResponse::objects($value, 'matches')),
            AlphaResponse::string($value, 'metric'),
        );
    }
}
