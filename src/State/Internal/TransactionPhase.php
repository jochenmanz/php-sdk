<?php

declare(strict_types=1);

namespace Dapr\State\Internal;

/**
 * @internal
 */
enum TransactionPhase
{
    case New;
    /** `begin()` is awaiting the store; external writes are rejected because the load would overwrite them. */
    case Loading;
    /** `begin()` is applying loaded values synchronously; internal assignments bypass change tracking. */
    case Hydrating;
    case Open;
    case Committing;
    case Committed;
}
