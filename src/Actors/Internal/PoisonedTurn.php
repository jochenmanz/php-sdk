<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

/**
 * Turn exit decision indicating a turn left while its generation was poisoned (sibling unwind or in-flight nested
 * rollback) and must fail instead of reporting a clean commit.
 *
 * @internal
 */
final readonly class PoisonedTurn {}
