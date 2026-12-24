<?php

declare(strict_types=1);

namespace Dapr\Client;

final readonly class BulkPublishFailedEntry
{
    /**
     * @internal
     *
     * @param array{entryId?: string, event?: mixed, contentType?: mixed, metadata?: mixed} $originalMessage the
     *        message in the form that `publishBulk()` takes, to publish it again; empty when the sidecar reported an ID
     *        that was not sent
     */
    public function __construct(
        public string $entryId,
        public string $error,
        public array $originalMessage = [],
    ) {}
}
