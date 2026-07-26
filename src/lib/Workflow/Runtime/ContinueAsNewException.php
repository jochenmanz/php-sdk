<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

/**
 * Exception thrown when a workflow calls continueAsNew.
 */
class ContinueAsNewException extends \RuntimeException
{
    public function __construct(
        public readonly mixed $newInput,
    ) {
        parent::__construct('Workflow continuing as new instance');
    }
}
