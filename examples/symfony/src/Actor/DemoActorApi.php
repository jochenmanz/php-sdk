<?php

declare(strict_types=1);

namespace App\Actor;

#[\Dapr\Actors\Attributes\ActorInterface]
interface DemoActorApi
{
    public function increment(): int;

    public function getCounter(): int;

    public function reset(): void;
}
