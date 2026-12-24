<?php

declare(strict_types=1);

namespace Dapr\State\Internal;

/**
 * A value that is JSON already, so that a large one is not encoded twice.
 *
 * @internal
 */
final readonly class EncodedJson
{
    public function __construct(
        public string $json,
    ) {}
}
