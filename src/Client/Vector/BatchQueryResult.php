<?php

declare(strict_types=1);

namespace Dapr\Client\Vector;

use Dapr\Client\Internal\AlphaResponse;
use Dapr\Client\Search\ApiStatus;

/**
 * The answer to one query of a batch: either a response or an error.
 *
 * @experimental an alpha API of Dapr, which may change in any version
 */
final readonly class BatchQueryResult
{
    /** @internal */
    public function __construct(
        public ?VectorQueryResult $response,
        public ?ApiStatus $error,
    ) {}

    /**
     * @param array<array-key, mixed> $value
     *
     * @internal reads the sidecar's answer
     */
    public static function fromArray(array $value): self
    {
        if (is_array($value['error'] ?? null)) {
            return new self(null, ApiStatus::fromArray($value['error']));
        }
        return new self(VectorQueryResult::fromArray(AlphaResponse::object($value, 'response')), null);
    }
}
