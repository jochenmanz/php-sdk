<?php

declare(strict_types=1);

namespace Dapr\PubSub;

use InvalidArgumentException;
use JsonSerializable;

/**
 * Bulk-subscribe settings of a {@see Subscription}. With `enabled`, the sidecar delivers batches to the route.
 */
final readonly class BulkSubscribe implements JsonSerializable
{
    /**
     * @param int|null $maxMessagesCount most entries in one delivery; the sidecar's default applies when `null`
     * @param int|null $maxAwaitDurationMs longest wait, in milliseconds, to fill a batch; the sidecar's default
     *                                     applies when `null`
     *
     * @throws InvalidArgumentException when a limit is not positive
     */
    public function __construct(
        public bool $enabled = true,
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
     * @return array{enabled: bool, maxMessagesCount?: int, maxAwaitDurationMs?: int}
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        $json = ['enabled' => $this->enabled];
        if ($this->maxMessagesCount !== null) {
            $json['maxMessagesCount'] = $this->maxMessagesCount;
        }

        if ($this->maxAwaitDurationMs !== null) {
            $json['maxAwaitDurationMs'] = $this->maxAwaitDurationMs;
        }

        return $json;
    }
}
