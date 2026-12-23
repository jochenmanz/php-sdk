<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Actors;

interface IMultiArgumentActor
{
    public function withTwoArguments(string $first, string $second): void;
}
