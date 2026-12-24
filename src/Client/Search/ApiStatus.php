<?php

declare(strict_types=1);

namespace Dapr\Client\Search;

use Dapr\Client\Internal\AlphaResponse;

/**
 * @experimental an alpha API of Dapr, which may change in any version
 */
final readonly class ApiStatus
{
    /**
     * @internal
     *
     * @param list<array<array-key, mixed>> $details
     */
    public function __construct(
        public int $code,
        public string $message,
        public array $details = [],
    ) {}

    /**
     * @param array<array-key, mixed> $value
     *
     * @internal reads the sidecar's answer
     */
    public static function fromArray(array $value): self
    {
        return new self(
            is_int($value['code'] ?? null) ? $value['code'] : 0,
            AlphaResponse::string($value, 'message'),
            AlphaResponse::objects($value, 'details'),
        );
    }
}
