<?php

declare(strict_types=1);

namespace Dapr\Client;

final readonly class BulkPublishResponse
{
    public function __construct(
        public array $failedMessages = [],
    ) {}

    public function hasFailedMessages(): bool
    {
        return $this->failedMessages !== [];
    }
}
