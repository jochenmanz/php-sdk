<?php

declare(strict_types=1);

namespace Dapr\Client\Vector;

use Dapr\Client\Internal\AlphaResponse;
use Dapr\Client\Search\ApiStatus;

/** One batch slot: either a successful response or an item error, in request order. */
final readonly class BatchQueryResult
{
    private function __construct(
        public ?VectorQueryResult $response,
        public ?ApiStatus $error,
    ) {}

    /** @param array<array-key, mixed> $value */
    public static function fromArray(array $value): self
    {
        if (is_array($value['error'] ?? null)) {
            return new self(null, ApiStatus::fromArray($value['error']));
        }
        return new self(VectorQueryResult::fromArray(AlphaResponse::object($value, 'response')), null);
    }
}
