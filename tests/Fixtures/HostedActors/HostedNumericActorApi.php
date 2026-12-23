<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\HostedActors;

#[\Dapr\Actors\Attributes\ActorInterface]
interface HostedNumericActorApi
{
    public function put(string $value): void;

    public function instance(): int;

    public function reenter(): void;
}
