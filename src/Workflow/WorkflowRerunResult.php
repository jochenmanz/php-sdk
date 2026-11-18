<?php

declare(strict_types=1);

namespace Dapr\Workflow;

/** The new instance identity assigned by the sidecar, including when no ID was requested. */
final readonly class WorkflowRerunResult
{
    public function __construct(
        public string $newInstanceId,
        public bool $staged = false,
    ) {}
}
