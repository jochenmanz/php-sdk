<?php

declare(strict_types=1);

namespace Dapr\Testing;

/**
 * A call of an activity that {@see WorkflowTester} ran. Every attempt of a retried call counts.
 */
final readonly class ActivityCall
{
    /**
     * @internal
     *
     * @param mixed $input as the activity received it, so objects are arrays
     * @param ?string $appId the other app that the workflow called, if any
     */
    public function __construct(
        public string $name,
        public mixed $input,
        public string $workflowId,
        public ?string $appId = null,
    ) {}
}
