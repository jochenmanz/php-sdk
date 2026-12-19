<?php

declare(strict_types=1);

namespace Dapr\Client;

readonly class BulkPublishFailedEntry
{
    public function __construct(
        public string $entryId,
        public string $error,
        public array $originalMessage = [],
    ) {}
}
