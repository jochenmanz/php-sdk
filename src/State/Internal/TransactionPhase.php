<?php

declare(strict_types=1);

namespace Dapr\State\Internal;

/**
 * Where a `TransactionalState` is in its life: constructed, loading its keys inside `begin()`, collecting writes, sending them
 * in `commit()`, or committed.
 *
 * @internal
 */
enum TransactionPhase
{
    case New;
    case Loading;
    case Open;
    case Committing;
    case Committed;
}
