<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Actors;

class ActivationCountingActor extends ActorClass
{
    public static int $activationCount = 0;
    public string $initialized;

    #[\Override]
    public function onActivation(): void
    {
        self::$activationCount++;
        $this->initialized = 'ready';
    }
}
