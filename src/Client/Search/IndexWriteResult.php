<?php

declare(strict_types=1);

namespace Dapr\Client\Search;

use Dapr\Client\Internal\AlphaResponse;

/** QUEUED acknowledges acceptance only. Inspect failedItems even when COMPLETED. */
final readonly class IndexWriteResult
{
    /** @param list<FailedItem> $failedItems */
    public function __construct(
        public string $ack,
        public array $failedItems = [],
    ) {}

    /** @param array<array-key, mixed> $value */
    public static function fromArray(array $value): self
    {
        return new self(
            AlphaResponse::string($value, 'ack'),
            array_map(FailedItem::fromArray(...), AlphaResponse::objects($value, 'failedItems')),
        );
    }
}
