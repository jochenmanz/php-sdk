<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

use LogicException;
use UnitEnum;

/**
 * An SDK object was asked to do something its current state does not allow, such as writing to a committed
 * transaction. It signals misuse by the caller. Input from the sidecar is tolerated instead of rejected.
 */
class IllegalStateTransition extends LogicException implements DaprThrowable
{
    public static function of(object $subject, UnitEnum|string $from, string $trigger): self
    {
        $state = $from instanceof UnitEnum ? $from->name : $from;

        return new self($subject::class . " cannot {$trigger} while {$state}");
    }
}
