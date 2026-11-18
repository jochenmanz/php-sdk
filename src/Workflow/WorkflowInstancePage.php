<?php

declare(strict_types=1);

namespace Dapr\Workflow;

/** A single page of workflow IDs. Pass the opaque continuation token unchanged to the next request. */
final readonly class WorkflowInstancePage
{
    /** @param list<string> $instanceIds */
    public function __construct(
        public array $instanceIds,
        #[\SensitiveParameter]
        public ?string $continuationToken = null,
    ) {}
}
