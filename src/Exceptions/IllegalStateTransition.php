<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

use LogicException;
use UnitEnum;

/**
 * Thrown when an SDK object is invoked in an invalid lifecycle state (e.g., saving a state object twice without
 * loading it in between).
 * Indicates caller misuse; malformed input from the sidecar is tolerated rather than rejected here.
 */
class IllegalStateTransition extends LogicException implements DaprThrowable
{
    /**
     * @internal
     */
    public static function of(object $subject, UnitEnum|string $from, string $trigger): self
    {
        $state = $from instanceof UnitEnum ? $from->name : $from;

        return new self($subject::class . " cannot {$trigger} while {$state}");
    }
}
