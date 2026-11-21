<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

/**
 * Turn exit decision indicating a nested turn returned cleanly while enclosing turns remain open.
 *
 * @internal
 */
final readonly class SharedTurn {}
