<?php

declare(strict_types=1);

namespace Dapr\Mocks;

use Dapr\Concurrency\Concurrent;

/** A value whose JSON form takes a moment, as one that looks something up may: serializing it suspends the task. */
final readonly class SuspendingJson implements \JsonSerializable
{
    public function __construct(
        private string $value,
    ) {}

    #[\Override]
    public function jsonSerialize(): string
    {
        Concurrent::delay(0.001);

        return $this->value;
    }
}
