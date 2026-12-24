<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

/**
 * The turn must fail: it threw, or it returned from an activation that is poisoned. Nothing is committed.
 *
 * @internal
 */
final readonly class PoisonedTurn {}
