<?php

declare(strict_types=1);

namespace Dapr\Client;

final readonly class BulkPublishResponse
{
    /**
     * @internal
     *
     * @param list<BulkPublishFailedEntry> $failedMessages
     */
    public function __construct(
        public array $failedMessages = [],
    ) {}
}
