<?php

declare(strict_types=1);

namespace Dapr\Client;

final readonly class BulkPublishFailedEntry
{
    public function __construct(
        public string $entryId,
        public string $error,
        public array $originalMessage = [],
    ) {}
}
