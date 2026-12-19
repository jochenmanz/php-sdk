<?php

declare(strict_types=1);

namespace Dapr\State\Internal;

/**
 * @internal
 */
enum TransactionPhase
{
    case New;
    /** `begin()` waits for the store. Writes by anyone else are refused: the load would replace them. */
    case Loading;
    /** `begin()` assigns what it read, synchronously. Its own assignments pass the accessors; they are not changes. */
    case Hydrating;
    case Open;
    case Committing;
    case Committed;
}
