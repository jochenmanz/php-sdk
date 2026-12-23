<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime\Action;

/**
 * @internal
 */
final readonly class TerminateOrchestration implements OrchestrationAction
{
    public function __construct(
        public mixed $output,
    ) {}
}
