<?php

declare(strict_types=1);

namespace Dapr\Client\Search;

use Dapr\Client\Internal\AlphaResponse;

/**
 * `INDEX_ACK_QUEUED` acknowledges only that the write was accepted. Inspect `$failedItems` even after
 * `INDEX_ACK_COMPLETED`.
 *
 * @experimental an alpha API of Dapr, which may change in any version
 */
final readonly class IndexWriteResult
{
    /**
     * @internal
     *
     * @param string $ack `INDEX_ACK_QUEUED` or `INDEX_ACK_COMPLETED`
     * @param list<FailedItem> $failedItems
     */
    public function __construct(
        public string $ack,
        public array $failedItems = [],
    ) {}

    /**
     * @param array<array-key, mixed> $value
     *
     * @internal reads the sidecar's answer
     */
    public static function fromArray(array $value): self
    {
        return new self(
            AlphaResponse::string($value, 'ack'),
            array_map(FailedItem::fromArray(...), AlphaResponse::objects($value, 'failedItems')),
        );
    }
}
