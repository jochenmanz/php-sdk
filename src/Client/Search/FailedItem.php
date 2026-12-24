<?php

declare(strict_types=1);

namespace Dapr\Client\Search;

use Dapr\Client\Internal\AlphaResponse;

/**
 * @experimental an alpha API of Dapr, which may change in any version
 */
final readonly class FailedItem
{
    /** @internal */
    public function __construct(
        public string $id,
        public ApiStatus $error,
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
            ApiStatus::fromArray(AlphaResponse::object($value, 'error')),
        );
    }
}
