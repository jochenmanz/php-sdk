<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal;

use Dapr\Exceptions\DaprThrowable;

/**
 * Exception thrown when a workflow calls continueAsNew.
 *
 * @internal
 */
final class ContinueAsNewException extends \RuntimeException implements DaprThrowable
{
    public function __construct(
        public readonly mixed $newInput,
    ) {
        parent::__construct('Workflow continuing as new instance');
    }
}
