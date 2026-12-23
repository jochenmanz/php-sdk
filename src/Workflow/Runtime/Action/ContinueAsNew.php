<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime\Action;

/**
 * The workflow restarts under the same instance ID with a new input.
 *
 * @internal
 */
final readonly class ContinueAsNew implements OrchestrationAction
{
    public function __construct(
        public mixed $newInput,
    ) {}
}
