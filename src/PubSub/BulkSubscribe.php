<?php

declare(strict_types=1);

namespace Dapr\PubSub;

use InvalidArgumentException;
use JsonSerializable;

/**
 * Lets the sidecar deliver the events of a {@see Subscription} in batches. The handler still gets them one by one.
 */
final readonly class BulkSubscribe implements JsonSerializable
{
    /**
     * @param int|null $maxMessagesCount maximum entries per delivery; uses the sidecar default when `null`
     * @param int|null $maxAwaitDurationMs maximum wait (ms) to fill a batch; uses the sidecar default when `null`
     *
     * @throws InvalidArgumentException when either limit is not positive
     */
    public function __construct(
        public ?int $maxMessagesCount = null,
        public ?int $maxAwaitDurationMs = null,
    ) {
        if ($maxMessagesCount !== null && $maxMessagesCount < 1) {
            throw new InvalidArgumentException('maxMessagesCount must be positive');
        }

        if ($maxAwaitDurationMs !== null && $maxAwaitDurationMs < 1) {
            throw new InvalidArgumentException('maxAwaitDurationMs must be positive');
        }
    }

    /**
     * @return array{enabled: true, maxMessagesCount?: int, maxAwaitDurationMs?: int}
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        $json = ['enabled' => true];
        if ($this->maxMessagesCount !== null) {
            $json['maxMessagesCount'] = $this->maxMessagesCount;
        }

        if ($this->maxAwaitDurationMs !== null) {
            $json['maxAwaitDurationMs'] = $this->maxAwaitDurationMs;
        }

        return $json;
    }
}
